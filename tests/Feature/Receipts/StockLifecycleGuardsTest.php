<?php

namespace Tests\Feature\Receipts;

use App\Actions\Products\ArchiveProduct;
use App\Actions\Products\ReactivateProduct;
use App\Actions\Products\UpdateProduct;
use App\Actions\Receipts\PostReceipt;
use App\Actions\Suppliers\ArchiveSupplier;
use App\Actions\Warehouses\DeactivateWarehouse;
use App\Actions\Warehouses\ReactivateWarehouse;
use App\Enums\StockDocumentStatus;
use App\Enums\StockMovementType;
use App\Enums\UnitOfMeasurement;
use App\Enums\UserRole;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StockLifecycleGuardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_positive_stock_blocks_product_archive_and_warehouse_deactivation(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $emptyWarehouse = Warehouse::factory()->create();
        $stockedWarehouse = Warehouse::factory()->create();
        // An existing zero row must not hide another warehouse's positive balance.
        InventoryBalance::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $emptyWarehouse->id,
        ]);
        $receipt = $this->postReceipt($admin, $product, $stockedWarehouse, '4.125');

        $this->assertValidationError('product', fn () => app(ArchiveProduct::class)->handle($admin, $product));
        $this->assertValidationError('warehouse', fn () => app(DeactivateWarehouse::class)->handle($admin, $stockedWarehouse));

        $this->assertTrue($product->refresh()->is_active);
        $this->assertTrue($stockedWarehouse->refresh()->is_active);
        $this->assertSame('4.125', InventoryBalance::query()->where('warehouse_id', $stockedWarehouse->id)->sole()->quantity);
        $this->assertSame('4.125', StockMovement::query()->sole()->quantity_delta);
        $this->assertSame(StockDocumentStatus::Posted, $receipt->refresh()->status);

        app(DeactivateWarehouse::class)->handle($admin, $emptyWarehouse);
        $this->assertFalse($emptyWarehouse->refresh()->is_active);
    }

    public function test_first_movement_blocks_unit_change_even_after_stock_returns_to_zero(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $manager = User::factory()->create(['role' => UserRole::Manager]);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $warehouse = Warehouse::factory()->create();
        $receipt = $this->postReceipt($admin, $product, $warehouse, '2.125');

        // Construct a reconciled issue-history fixture, not an operational issue
        // use case (ISS has not been implemented yet).
        $issue = StockDocument::factory()->issue()->posted()->create([
            'warehouse_id' => $warehouse->id,
            'posted_by' => $admin->id,
        ]);
        $line = StockDocumentLine::factory()->create([
            'stock_document_id' => $issue->id,
            'product_id' => $product->id,
            'unit' => UnitOfMeasurement::Kilogram,
            'quantity' => '2.125',
            'product_sku_snapshot' => $product->sku,
            'product_name_snapshot' => $product->name,
        ]);
        (new StockMovement)->forceFill([
            'stock_document_id' => $issue->id,
            'stock_document_line_id' => $line->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'actor_id' => $admin->id,
            'type' => StockMovementType::Issue,
            'unit' => UnitOfMeasurement::Kilogram,
            'quantity_delta' => '-2.125',
            'occurred_at' => $issue->posted_at,
        ])->save();
        InventoryBalance::query()->sole()->forceFill(['quantity' => '0.000'])->save();

        // The manager has no assignment to this warehouse, but the history guard is global.
        $this->assertValidationError('unit', fn () => app(UpdateProduct::class)->handle(
            $manager, $product, $product->category_id, 'Must not change', null, 'pcs',
        ));
        $this->assertSame(UnitOfMeasurement::Kilogram, $product->refresh()->unit);
        $this->assertNotSame('Must not change', $product->name);
        $this->assertSame('0.000', InventoryBalance::query()->sole()->quantity);
        $this->assertSame(2, StockMovement::query()->count());

        $oldSnapshot = $receipt->lines()->sole()->product_name_snapshot;
        app(UpdateProduct::class)->handle(
            $manager, $product, $product->category_id, 'Renamed material', null, 'kg',
        );
        $this->assertSame('Renamed material', $product->refresh()->name);
        $this->assertSame($oldSnapshot, $receipt->lines()->sole()->product_name_snapshot);

        app(ArchiveProduct::class)->handle($admin, $product);
        app(DeactivateWarehouse::class)->handle($admin, $warehouse);
        $this->assertFalse($product->refresh()->is_active);
        $this->assertFalse($warehouse->refresh()->is_active);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseCount('stock_documents', 2);

        app(ReactivateProduct::class)->handle($admin, $product);
        app(ReactivateWarehouse::class)->handle($admin, $warehouse);
        $this->assertTrue($product->refresh()->is_active);
        $this->assertTrue($warehouse->refresh()->is_active);
        $this->assertValidationError('unit', fn () => app(UpdateProduct::class)->handle(
            $admin, $product, $product->category_id, $product->name, null, 'pcs',
        ));
    }

    public function test_product_without_movement_history_can_change_unit_even_with_draft_references(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $document = StockDocument::factory()->create();
        $line = StockDocumentLine::factory()->create([
            'stock_document_id' => $document->id,
            'product_id' => $product->id,
            'unit' => UnitOfMeasurement::Kilogram,
            'quantity' => '2.000',
        ]);

        app(UpdateProduct::class)->handle($admin, $product, $product->category_id, $product->name, null, 'pcs');

        $this->assertSame(UnitOfMeasurement::Piece, $product->refresh()->unit);
        $this->assertSame(UnitOfMeasurement::Kilogram, $line->refresh()->unit);
        $this->assertValidationError('lines.0.unit', fn () => app(PostReceipt::class)->handle($admin, $document, 1));
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_supplier_can_be_archived_after_posting_but_cannot_be_used_for_new_posting(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $receipt = $this->postReceipt($admin, $product, $warehouse, '1.000');
        $supplier = $receipt->supplier;
        $draft = StockDocument::factory()->create(['warehouse_id' => $warehouse->id, 'supplier_id' => $supplier->id]);
        StockDocumentLine::factory()->create([
            'stock_document_id' => $draft->id,
            'product_id' => $product->id,
            'unit' => $product->unit,
            'quantity' => '1.000',
        ]);
        $originalName = $receipt->supplier_name_snapshot;

        app(ArchiveSupplier::class)->handle($admin, $supplier);

        $this->assertFalse($supplier->refresh()->is_active);
        $this->assertValidationError('supplier_id', fn () => app(PostReceipt::class)->handle($admin, $draft, 1));
        $this->assertSame($originalName, $receipt->refresh()->supplier_name_snapshot);
        $this->assertSame(StockDocumentStatus::Posted, $receipt->status);
        $this->assertSame(StockDocumentStatus::Draft, $draft->refresh()->status);
        $this->assertSame('1.000', InventoryBalance::query()->sole()->quantity);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    private function postReceipt(User $actor, Product $product, Warehouse $warehouse, string $quantity): StockDocument
    {
        $document = StockDocument::factory()->create(['warehouse_id' => $warehouse->id]);
        StockDocumentLine::factory()->create([
            'stock_document_id' => $document->id,
            'product_id' => $product->id,
            'unit' => $product->unit,
            'quantity' => $quantity,
        ]);

        return app(PostReceipt::class)->handle($actor, $document, 1)->refresh();
    }

    private function assertValidationError(string $field, callable $action): void
    {
        try {
            $action();
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }
}
