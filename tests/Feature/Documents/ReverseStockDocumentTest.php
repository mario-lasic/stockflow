<?php

namespace Tests\Feature\Documents;

use App\Actions\Documents\ReverseStockDocument;
use App\Actions\Issues\PostIssue;
use App\Actions\Products\ArchiveProduct;
use App\Actions\Products\ReactivateProduct;
use App\Actions\Receipts\PostReceipt;
use App\Actions\Suppliers\ArchiveSupplier;
use App\Actions\Warehouses\DeactivateWarehouse;
use App\Actions\Warehouses\ReactivateWarehouse;
use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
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
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReverseStockDocumentTest extends TestCase
{
    use RefreshDatabase;

    public static function permittedRolesAndTypes(): array
    {
        return [
            'administrator receipt' => [UserRole::Admin, StockDocumentType::Receipt],
            'manager receipt' => [UserRole::Manager, StockDocumentType::Receipt],
            'administrator issue' => [UserRole::Admin, StockDocumentType::Issue],
            'manager issue' => [UserRole::Manager, StockDocumentType::Issue],
        ];
    }

    #[DataProvider('permittedRolesAndTypes')]
    public function test_full_reversal_compensates_each_original_movement_and_preserves_history(UserRole $role, StockDocumentType $type): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00:00'));
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $actor = User::factory()->create(['role' => $role]);
        $warehouse = Warehouse::factory()->create();
        if ($role === UserRole::Manager) {
            $actor->warehouses()->attach($warehouse->id);
        }

        $kg = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $pcs = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $items = [[$kg, '1.125'], [$pcs, '2.000']];
        if ($type === StockDocumentType::Issue) {
            $this->createAndPostDocument($admin, StockDocumentType::Receipt, $warehouse, [[$kg, '5.125'], [$pcs, '5.000']]);
        }

        $document = $this->createAndPostDocument($admin, $type, $warehouse, $items)->refresh();
        $original = $document->getAttributes();
        $lines = $document->lines()->orderBy('id')->get()->map->getAttributes()->all();
        $originalMovements = StockMovement::query()->where('stock_document_id', $document->id)->orderBy('id')->get();
        $originalMovementData = $originalMovements->map->getAttributes()->all();

        $this->travelTo(CarbonImmutable::parse('2026-12-20 11:15:00'));
        $reversed = app(ReverseStockDocument::class)->handle($actor, $document, 2, '  Correction of posting  ')->refresh();

        $this->assertSame(StockDocumentStatus::Reversed, $reversed->status);
        $this->assertSame(3, $reversed->lock_version);
        foreach (['type', 'warehouse_id', 'supplier_id', 'created_by', 'posted_by', 'posted_at', 'reason', 'external_reference', 'warehouse_code_snapshot', 'warehouse_name_snapshot', 'supplier_name_snapshot'] as $field) {
            $this->assertSame($original[$field], $reversed->getAttributes()[$field]);
        }

        $reversal = $reversed->reversal()->sole();
        $this->assertSame($actor->id, $reversal->actor_id);
        $this->assertSame('Correction of posting', $reversal->reason);
        $this->assertSame('2026-12-20 11:15:00', $reversal->occurred_at->format('Y-m-d H:i:s'));
        $this->assertSame($document->id, $reversal->document->id);
        $this->assertSame($lines, $document->lines()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame($originalMovementData, StockMovement::query()->whereIn('id', $originalMovements->modelKeys())->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame(2, $reversal->movements()->count());

        foreach ($originalMovements as $movement) {
            $inverse = $reversal->movements()->where('reverses_movement_id', $movement->id)->sole();
            $this->assertSame(StockMovementType::Reversal, $inverse->type);
            $this->assertSame($movement->stock_document_id, $inverse->stock_document_id);
            $this->assertSame($movement->stock_document_line_id, $inverse->stock_document_line_id);
            $this->assertSame($movement->product_id, $inverse->product_id);
            $this->assertSame($movement->warehouse_id, $inverse->warehouse_id);
            $this->assertSame($movement->unit, $inverse->unit);
            $this->assertSame($actor->id, $inverse->actor_id);
            $this->assertEquals($reversal->occurred_at, $inverse->occurred_at);
            $this->assertSame(
                $type === StockDocumentType::Receipt ? '-'.$movement->quantity_delta : ltrim($movement->quantity_delta, '-'),
                $inverse->quantity_delta,
            );
        }

        $this->assertReconciled($warehouse, $kg, $type === StockDocumentType::Receipt ? '0.000' : '5.125');
        $this->assertReconciled($warehouse, $pcs, $type === StockDocumentType::Receipt ? '0.000' : '5.000');
        $this->assertDatabaseCount('stock_document_reversals', 1);
        $this->assertFalse(Gate::forUser($actor)->allows('update', $reversed));
        $this->assertFalse(Gate::forUser($actor)->allows('delete', $reversed));
    }

    public function test_insufficient_second_line_rolls_back_the_entire_receipt_reversal(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $first = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $second = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $receipt = $this->createAndPostDocument($actor, StockDocumentType::Receipt, $warehouse, [[$first, '5.000'], [$second, '3.125']]);
        $issue = $this->createAndPostDocument($actor, StockDocumentType::Issue, $warehouse, [[$second, '2.125']]);

        $errors = $this->errors($actor, $receipt, 2);
        $this->assertStringContainsString('Insufficient stock', $errors['lines.1.quantity'][0]);
        $this->assertStringContainsString('1.000 kg', $errors['lines.1.quantity'][0]);
        $this->assertStringContainsString('3.125 kg', $errors['lines.1.quantity'][0]);
        $this->assertStillPosted($receipt, 3);
        $this->assertReconciled($warehouse, $first, '5.000');
        $this->assertReconciled($warehouse, $second, '1.000');

        app(ReverseStockDocument::class)->handle($actor, $issue, 2, 'Restore material');
        app(ReverseStockDocument::class)->handle($actor, $receipt, 2, 'Correct opening receipt');

        $this->assertSame(StockDocumentStatus::Reversed, $receipt->refresh()->status);
        $this->assertSame(StockDocumentStatus::Reversed, $issue->refresh()->status);
        $this->assertDatabaseCount('stock_document_reversals', 2);
        $this->assertDatabaseCount('stock_movements', 6);
        $this->assertReconciled($warehouse, $first, '0.000');
        $this->assertReconciled($warehouse, $second, '0.000');
    }

    public function test_issue_reversal_cannot_overflow_the_current_balance(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $this->createAndPostDocument($actor, StockDocumentType::Receipt, $warehouse, [[$product, '999999999999.999']]);
        $issue = $this->createAndPostDocument($actor, StockDocumentType::Issue, $warehouse, [[$product, '0.001']]);
        $this->createAndPostDocument($actor, StockDocumentType::Receipt, $warehouse, [[$product, '0.001']]);

        $this->assertArrayHasKey('lines.0.quantity', $this->errors($actor, $issue, 2));
        $this->assertStillPosted($issue, 3);
        $this->assertReconciled($warehouse, $product, '999999999999.999');
    }

    public static function invalidReasons(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'whitespace' => [" \t\n "],
            'unicode whitespace' => ["\u{00A0}"],
            'embedded null' => ["error\0reason"],
            'too long' => [str_repeat('x', 1001)],
        ];
    }

    #[DataProvider('invalidReasons')]
    public function test_reason_is_required_and_bounded(?string $reason): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create();
        $document = $this->createAndPostDocument($actor, StockDocumentType::Receipt, $warehouse, [[$product, '1.000']]);

        $this->assertArrayHasKey('reason', $this->errors($actor, $document, 2, $reason));
        $this->assertStillPosted($document, 1);
    }

    public function test_draft_stale_and_repeated_reversals_are_rejected(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create();
        $document = $this->draft(StockDocumentType::Receipt, $warehouse, [[$product, '1.000']]);

        $this->assertArrayHasKey('document', $this->errors($actor, $document, 1));
        $this->assertSame(StockDocumentStatus::Draft, $document->refresh()->status);
        $this->assertDatabaseCount('stock_document_reversals', 0);
        $this->assertDatabaseCount('stock_movements', 0);

        app(PostReceipt::class)->handle($actor, $document, 1);

        $this->assertArrayHasKey('lock_version', $this->errors($actor, $document, 1));
        $this->assertStillPosted($document, 1);
        app(ReverseStockDocument::class)->handle($actor, $document, 2, 'Correction');

        $errors = $this->errors($actor, $document, 2);
        $this->assertSame('This document has already been reversed.', $errors['document'][0]);
        $this->assertSame(3, $document->refresh()->lock_version);
        $this->assertDatabaseCount('stock_document_reversals', 1);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertReconciled($warehouse, $product, '0.000');
    }

    public static function deniedActors(): array
    {
        return [
            'assigned operator' => [UserRole::Operator, true, true, true],
            'unassigned manager' => [UserRole::Manager, false, true, true],
            'inactive manager' => [UserRole::Manager, true, false, true],
            'unverified manager' => [UserRole::Manager, true, true, false],
            'inactive admin' => [UserRole::Admin, false, false, true],
            'unverified admin' => [UserRole::Admin, false, true, false],
        ];
    }

    #[DataProvider('deniedActors')]
    public function test_denied_actor_cannot_reverse_even_with_a_valid_reason(UserRole $role, bool $assigned, bool $active, bool $verified): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $actor = User::factory()->create([
            'role' => $role,
            'is_active' => $active,
            'email_verified_at' => $verified ? now() : null,
        ]);
        $warehouse = Warehouse::factory()->create();
        if ($assigned) {
            $actor->warehouses()->attach($warehouse->id);
        }
        $product = Product::factory()->create();
        $document = $this->createAndPostDocument($admin, StockDocumentType::Receipt, $warehouse, [[$product, '1.000']]);

        $this->assertFalse(Gate::forUser($actor)->allows('reverse', $document));

        try {
            app(ReverseStockDocument::class)->handle($actor, $document, 2, 'Correction');
            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertStillPosted($document, 1);
            $this->assertReconciled($warehouse, $product, '1.000');
        }
    }

    public function test_fresh_permission_is_required_even_when_actor_model_is_stale(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $manager = User::factory()->create(['role' => UserRole::Manager]);
        $warehouse = Warehouse::factory()->create();
        $manager->warehouses()->attach($warehouse->id);
        $product = Product::factory()->create();
        $document = $this->createAndPostDocument($admin, StockDocumentType::Receipt, $warehouse, [[$product, '1.000']]);
        DB::table('users')->where('id', $manager->id)->update(['role' => UserRole::Operator->value]);

        try {
            app(ReverseStockDocument::class)->handle($manager, $document, 2, 'Correction');
            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertStillPosted($document, 1);
        }
    }

    public function test_archived_supplier_does_not_prevent_historical_receipt_reversal(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create();
        $receipt = $this->createAndPostDocument($actor, StockDocumentType::Receipt, $warehouse, [[$product, '1.000']]);
        $supplier = $receipt->supplier;
        $this->assertNotNull($supplier);
        app(ArchiveSupplier::class)->handle($actor, $supplier);

        app(ReverseStockDocument::class)->handle($actor, $receipt, 2, 'Correct archived supplier receipt');

        $this->assertFalse($supplier->refresh()->is_active);
        $this->assertSame(StockDocumentStatus::Reversed, $receipt->refresh()->status);
        $this->assertNotNull($receipt->supplier_name_snapshot);
        $this->assertReconciled($warehouse, $product, '0.000');
    }

    public function test_archived_product_and_inactive_warehouse_require_reactivation_before_issue_reversal(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $this->createAndPostDocument($actor, StockDocumentType::Receipt, $warehouse, [[$product, '2.000']]);
        $issue = $this->createAndPostDocument($actor, StockDocumentType::Issue, $warehouse, [[$product, '2.000']]);

        app(ArchiveProduct::class)->handle($actor, $product);
        $this->assertArrayHasKey('lines.0.product_id', $this->errors($actor, $issue, 2));
        $this->assertStillPosted($issue, 2);
        app(ReactivateProduct::class)->handle($actor, $product);

        app(DeactivateWarehouse::class)->handle($actor, $warehouse);
        $this->assertArrayHasKey('warehouse_id', $this->errors($actor, $issue, 2));
        $this->assertStillPosted($issue, 2);
        app(ReactivateWarehouse::class)->handle($actor, $warehouse);

        app(ReverseStockDocument::class)->handle($actor, $issue, 2, 'Restore consumption');
        $this->assertReconciled($warehouse, $product, '2.000');
    }

    public function test_missing_original_movements_are_not_reconstructed_from_document_lines(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $document = $this->createAndPostDocument($actor, StockDocumentType::Receipt, $warehouse, [[$product, '1.000']]);
        // Deliberately corrupt a test fixture; this is not an allowed application operation.
        DB::table('stock_movements')->where('stock_document_id', $document->id)->delete();

        $this->assertArrayHasKey('document', $this->errors($actor, $document, 2));
        $this->assertStillPosted($document, 0);
        $this->assertSame('1.000', InventoryBalance::query()->sole()->quantity);
    }

    public function test_mismatched_original_delta_is_rejected_without_writing_a_compensation(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $document = $this->createAndPostDocument($actor, StockDocumentType::Receipt, $warehouse, [[$product, '2.000']]);
        DB::table('stock_movements')->where('stock_document_id', $document->id)->update(['quantity_delta' => '1.000']);

        $this->assertArrayHasKey('lines.0.quantity', $this->errors($actor, $document, 2));
        $this->assertStillPosted($document, 1);
        $this->assertSame('2.000', InventoryBalance::query()->sole()->quantity);
    }

    public function test_database_failure_after_first_compensation_rolls_back_everything(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $first = Product::factory()->create();
        $second = Product::factory()->create();
        $document = $this->createAndPostDocument($actor, StockDocumentType::Receipt, $warehouse, [[$first, '2.000'], [$second, '3.000']]);

        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_test_reject_reversal CHECK (type <> 'reversal' OR product_id <> ".(int) $second->id.')');

        try {
            app(ReverseStockDocument::class)->handle($actor, $document, 2, 'Correction');
            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', (string) $exception->getCode());
        }

        $this->assertStillPosted($document, 2);
        $this->assertReconciled($warehouse, $first, '2.000');
        $this->assertReconciled($warehouse, $second, '3.000');
    }

    /** @param list<array{Product, string}> $items */
    private function draft(StockDocumentType $type, Warehouse $warehouse, array $items): StockDocument
    {
        $document = StockDocument::factory()->create(['type' => $type, 'warehouse_id' => $warehouse->id]);

        foreach ($items as [$product, $quantity]) {
            StockDocumentLine::factory()->create([
                'stock_document_id' => $document->id,
                'product_id' => $product->id,
                'unit' => $product->unit,
                'quantity' => $quantity,
            ]);
        }

        return $document;
    }

    /** @param list<array{Product, string}> $items */
    private function createAndPostDocument(User $actor, StockDocumentType $type, Warehouse $warehouse, array $items): StockDocument
    {
        $draft = $this->draft($type, $warehouse, $items);

        return $type === StockDocumentType::Receipt
            ? app(PostReceipt::class)->handle($actor, $draft, 1)
            : app(PostIssue::class)->handle($actor, $draft, 1);
    }

    private function errors(User $actor, StockDocument $document, int $version, ?string $reason = 'Correction'): array
    {
        try {
            app(ReverseStockDocument::class)->handle($actor, $document, $version, $reason);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            return $exception->errors();
        }
    }

    private function assertStillPosted(StockDocument $document, int $movements): void
    {
        $this->assertSame(StockDocumentStatus::Posted, $document->refresh()->status);
        $this->assertSame(2, $document->lock_version);
        $this->assertDatabaseCount('stock_document_reversals', 0);
        $this->assertDatabaseCount('stock_movements', $movements);
    }

    private function assertReconciled(Warehouse $warehouse, Product $product, string $expected): void
    {
        $balance = InventoryBalance::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->sole();
        $sum = DB::table('stock_movements')
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)
            ->selectRaw('CAST(SUM(quantity_delta) AS TEXT) AS total')
            ->value('total');

        $this->assertSame($expected, $balance->quantity);
        $this->assertSame($expected, $sum);
    }
}
