<?php

declare(strict_types=1);

namespace Tests\Feature\Portfolio;

use App\Actions\Documents\ReverseStockDocument;
use App\Actions\Inventory\SetInventoryMinimum;
use App\Actions\Issues\CreateIssueDraft;
use App\Actions\Issues\PostIssue;
use App\Actions\Receipts\CreateReceiptDraft;
use App\Actions\Receipts\PostReceipt;
use App\Actions\Warehouses\RemoveWarehouseAssignment;
use App\Enums\StockDocumentStatus;
use App\Enums\StockMovementType;
use App\Enums\UnitOfMeasurement;
use App\Enums\UserRole;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Queries\Inventory\GetInventoryOverview;
use App\Queries\Inventory\GetInventoryQuantity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class PortfolioStockWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_posted_and_compensating_movements_reconcile_across_scoped_warehouses(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $manager = User::factory()->create(['role' => UserRole::Manager]);
        $operator = User::factory()->create(['role' => UserRole::Operator]);
        $unassigned = User::factory()->create(['role' => UserRole::Operator]);
        $warehouseA = Warehouse::factory()->create(['code' => 'WH-QA-A']);
        $warehouseB = Warehouse::factory()->create(['code' => 'WH-QA-B']);
        $manager->warehouses()->attach($warehouseA->id);
        $operator->warehouses()->attach($warehouseA->id);

        $supplier = Supplier::factory()->create();
        $pieces = Product::factory()->create(['sku' => 'QA-PCS', 'unit' => UnitOfMeasurement::Piece]);
        $weight = Product::factory()->create(['sku' => 'QA-KG', 'unit' => UnitOfMeasurement::Kilogram]);
        $minimumOnly = Product::factory()->create(['sku' => 'QA-MIN', 'unit' => UnitOfMeasurement::Piece]);

        $overview = app(GetInventoryOverview::class);
        $quantity = app(GetInventoryQuantity::class);
        $reverse = app(ReverseStockDocument::class);
        $minimum = app(SetInventoryMinimum::class);

        $this->assertSame('0.000', $quantity->handle($manager, $pieces, $warehouseA)->toDecimal());
        $minimum->handle($manager, $minimumOnly, $warehouseA, '1');
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->assertDatabaseCount('stock_movements', 0);

        $receiptA = $this->receiveForPortfolioWorkflow($admin, $warehouseA, $supplier, [
            ['product_id' => $pieces->id, 'quantity' => '8'],
            ['product_id' => $weight->id, 'quantity' => '2.125'],
        ]);
        $receiptB = $this->receiveForPortfolioWorkflow($admin, $warehouseB, $supplier, [
            ['product_id' => $pieces->id, 'quantity' => '11'],
            ['product_id' => $weight->id, 'quantity' => '3.125'],
        ]);

        $this->assertPairBalance($pieces, $warehouseA, '8.000');
        $this->assertPairBalance($weight, $warehouseA, '2.125');
        $this->assertLedgerReconciles();

        $issue = app(CreateIssueDraft::class)->handle($operator, $warehouseA->id, 'Portfolio consumption', null, [
            ['product_id' => $pieces->id, 'quantity' => '6'],
            ['product_id' => $weight->id, 'quantity' => '1.125'],
        ]);
        $this->assertDatabaseCount('stock_movements', 4);
        $this->assertPairBalance($pieces, $warehouseA, '8.000');

        $issue = app(PostIssue::class)->handle($operator, $issue, 1);
        $this->assertSame(StockDocumentStatus::Posted, $issue->status);
        $this->assertSame($operator->id, $issue->posted_by);
        $this->assertPairBalance($pieces, $warehouseA, '2.000');
        $this->assertPairBalance($weight, $warehouseA, '1.000');
        $this->assertLedgerReconciles();

        try {
            $reverse->handle($manager, $receiptA, 2, 'Unsafe receipt reversal');
            $this->fail('A receipt cannot be reversed after its stock has been consumed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('lines.0.quantity', $exception->errors());
        }

        $this->assertSame(StockDocumentStatus::Posted, $receiptA->refresh()->status);
        $this->assertDatabaseCount('stock_document_reversals', 0);
        $this->assertDatabaseCount('stock_movements', 6);
        $this->assertPairBalance($pieces, $warehouseA, '2.000');
        $this->assertPairBalance($weight, $warehouseA, '1.000');
        $this->assertLedgerReconciles();

        try {
            $reverse->handle($operator, $issue, 2, 'Unauthorized reversal');
            $this->fail('Operators cannot reverse documents.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('stock_document_reversals', 0);
        }

        try {
            $reverse->handle($manager, $receiptB, 2, 'Out-of-scope reversal');
            $this->fail('Managers cannot reverse documents in unassigned warehouses.');
        } catch (AuthorizationException) {
            $this->assertSame(StockDocumentStatus::Posted, $receiptB->refresh()->status);
        }

        $issue = $reverse->handle($manager, $issue, 2, 'Return consumed stock');
        $this->assertSame(StockDocumentStatus::Reversed, $issue->status);
        $this->assertPairBalance($pieces, $warehouseA, '8.000');
        $this->assertPairBalance($weight, $warehouseA, '2.125');
        $this->assertLedgerReconciles();

        $receiptA = $reverse->handle($manager, $receiptA, 2, 'Cancel original receipt');
        $this->assertSame(StockDocumentStatus::Reversed, $receiptA->status);
        $this->assertPairBalance($pieces, $warehouseA, '0.000');
        $this->assertPairBalance($weight, $warehouseA, '0.000');
        $this->assertPairBalance($pieces, $warehouseB, '11.000');
        $this->assertPairBalance($weight, $warehouseB, '3.125');
        $this->assertDatabaseCount('inventory_balances', 4);
        $this->assertDatabaseCount('stock_movements', 10);
        $this->assertDatabaseCount('stock_document_reversals', 2);
        $this->assertLedgerReconciles();

        foreach ([$receiptA, $issue] as $document) {
            $reversal = $document->reversal()->sole();
            $this->assertSame($manager->id, $reversal->actor_id);

            $originals = StockMovement::query()
                ->where('stock_document_id', $document->id)
                ->whereNull('reversal_id')
                ->get();

            $this->assertCount(2, $originals);

            foreach ($originals as $original) {
                $compensation = $original->reversedBy()->sole();
                $this->assertSame(StockMovementType::Reversal, $compensation->type);
                $this->assertSame($reversal->id, $compensation->reversal_id);
                $this->assertSame($original->stock_document_line_id, $compensation->stock_document_line_id);
                $this->assertSame($original->product_id, $compensation->product_id);
                $this->assertSame($original->warehouse_id, $compensation->warehouse_id);
                $this->assertSame($original->unit, $compensation->unit);
                $this->assertSame($manager->id, $compensation->actor_id);
                $this->assertSame(
                    str_starts_with($original->quantity_delta, '-')
                        ? substr($original->quantity_delta, 1)
                        : '-'.$original->quantity_delta,
                    $compensation->quantity_delta,
                );
            }
        }

        foreach ([$manager, $operator] as $scopedActor) {
            $page = $overview->handle($scopedActor);
            $this->assertSame(3, $page->total());
            foreach ($page->items() as $row) {
                $this->assertSame($warehouseA->id, $row->warehouse_id);
                $this->assertSame('0.000', $row->quantity);
                $this->assertSame('0.000', $row->total_quantity);
            }

            $this->assertSame(0, $overview->handle($scopedActor, $warehouseB->id, 'QA-PCS')->total());
            $lowStock = $overview->handle($scopedActor, lowStockOnly: true);
            $this->assertSame(1, $lowStock->total());
            $this->assertSame($minimumOnly->id, $lowStock->getCollection()->sole()->product_id);
            $this->assertFalse(InventoryBalance::query()->where('product_id', $minimumOnly->id)->exists());

            try {
                $quantity->handle($scopedActor, $pieces, $warehouseB);
                $this->fail('Direct quantity reads must enforce the same warehouse scope.');
            } catch (AuthorizationException) {
                $this->assertSame('0.000', $quantity->handle($scopedActor, $pieces, $warehouseA)->toDecimal());
            }

            $this->actingAsWithValidSession($scopedActor);
            $this->get(route('receipts.index'))->assertOk()
                ->assertSeeHtml('data-test="receipt-'.$receiptA->id.'"')
                ->assertDontSeeHtml('data-test="receipt-'.$receiptB->id.'"');
            $this->get(route('receipts.show', ['receiptId' => $receiptB->id]))->assertNotFound();
            $this->get(route('receipts.show', ['receiptId' => $receiptA->id]))->assertOk()
                ->assertSeeHtml('data-test="document-reversal-details"')
                ->assertSee('Cancel original receipt');
            $this->get(route('issues.show', ['issueId' => $issue->id]))->assertOk()
                ->assertSeeHtml('data-test="document-reversal-details"')
                ->assertSee('Return consumed stock');
        }

        $adminRows = $overview->handle($admin, search: 'QA-PCS')->getCollection();
        $this->assertCount(2, $adminRows);
        foreach ($adminRows as $row) {
            $this->assertSame('11.000', $row->total_quantity);
        }
        $this->assertSame('3.125', $quantity->handle($admin, $weight, $warehouseB)->toDecimal());

        $this->assertSame(0, $overview->handle($unassigned)->total());
        app(RemoveWarehouseAssignment::class)->handle($admin, $manager, $warehouseA);
        $this->assertSame(0, $overview->handle($manager)->total());
        $this->actingAsWithValidSession($manager);
        $this->get(route('receipts.show', ['receiptId' => $receiptA->id]))->assertNotFound();

        $this->assertLedgerReconciles();
    }

    /**
     * @param  list<array{product_id: int, quantity: string}>  $lines
     */
    private function receiveForPortfolioWorkflow(User $actor, Warehouse $warehouse, Supplier $supplier, array $lines): StockDocument
    {
        $draft = app(CreateReceiptDraft::class)->handle($actor, $warehouse->id, $supplier->id, null, $lines);

        return app(PostReceipt::class)->handle($actor, $draft, 1);
    }

    private function assertPairBalance(Product $product, Warehouse $warehouse, string $expected): void
    {
        $this->assertSame($expected, InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('warehouse_id', $warehouse->id)
            ->sole()->quantity);
    }

    private function assertLedgerReconciles(): void
    {
        // FULL OUTER JOIN catches missing balances AND balances without movement history.
        // PostgreSQL compares exact numeric values without any PHP float conversion.
        $differences = DB::select(<<<'SQL'
            SELECT COALESCE(b.product_id, l.product_id) AS product_id,
                   COALESCE(b.warehouse_id, l.warehouse_id) AS warehouse_id,
                   b.quantity AS balance,
                   l.quantity AS ledger_quantity
            FROM inventory_balances AS b
            FULL OUTER JOIN (
                SELECT product_id, warehouse_id, SUM(quantity_delta) AS quantity
                FROM stock_movements
                GROUP BY product_id, warehouse_id
            ) AS l
                ON l.product_id = b.product_id AND l.warehouse_id = b.warehouse_id
            WHERE b.id IS NULL
                OR l.product_id IS NULL
                OR b.quantity IS DISTINCT FROM l.quantity
            SQL);

        $this->assertSame([], $differences);
    }
}
