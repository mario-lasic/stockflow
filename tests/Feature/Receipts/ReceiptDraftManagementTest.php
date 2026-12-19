<?php

namespace Tests\Feature\Receipts;

use App\Actions\Receipts\CreateReceiptDraft;
use App\Actions\Receipts\DeleteReceiptDraft;
use App\Actions\Receipts\UpdateReceiptDraft;
use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Enums\UnitOfMeasurement;
use App\Enums\UserRole;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReceiptDraftManagementTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return [
            'administrator' => [UserRole::Admin],
            'manager' => [UserRole::Manager],
            'operator' => [UserRole::Operator],
        ];
    }

    #[DataProvider('roles')]
    public function test_authorized_actor_creates_multi_item_draft_without_affecting_inventory(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $warehouse = Warehouse::factory()->create();
        $supplier = Supplier::factory()->create();
        $kg = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $pcs = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        if ($role !== UserRole::Admin) {
            $actor->warehouses()->attach($warehouse->id);
        }

        $document = app(CreateReceiptDraft::class)->handle($actor, $warehouse->id, $supplier->id, 'DELIVERY-001', [
            ['product_id' => $kg->id, 'quantity' => '1.125'],
            ['product_id' => $pcs->id, 'quantity' => '2'],
        ])->refresh();

        $this->assertSame(StockDocumentType::Receipt, $document->type);
        $this->assertSame(StockDocumentStatus::Draft, $document->status);
        $this->assertSame(1, $document->lock_version);
        $this->assertSame($warehouse->id, $document->warehouse_id);
        $this->assertSame($supplier->id, $document->supplier_id);
        $this->assertSame($actor->id, $document->created_by);
        $this->assertSame('DELIVERY-001', $document->external_reference);
        $this->assertNull($document->posted_by);
        $this->assertNull($document->posted_at);
        $this->assertNull($document->warehouse_name_snapshot);

        $lines = $document->lines()->get()->keyBy('product_id');
        $this->assertCount(2, $lines);
        $this->assertSame(UnitOfMeasurement::Kilogram, $lines->get($kg->id)->unit);
        $this->assertSame('1.125', $lines->get($kg->id)->quantity);
        $this->assertSame(UnitOfMeasurement::Piece, $lines->get($pcs->id)->unit);
        $this->assertSame('2.000', $lines->get($pcs->id)->quantity);
        $this->assertNull($lines->get($kg->id)->product_sku_snapshot);
        $this->assertNull($lines->get($pcs->id)->product_name_snapshot);
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->assertDatabaseCount('inventory_minimums', 0);
    }

    public function test_empty_draft_is_allowed_before_posting(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $supplier = Supplier::factory()->create();

        $document = app(CreateReceiptDraft::class)->handle($actor, $warehouse->id, $supplier->id, null, []);

        $this->assertSame(StockDocumentStatus::Draft, $document->status);
        $this->assertSame(0, $document->lines()->count());
        $this->assertNull($document->external_reference);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_manager_can_replace_colleagues_draft_lines_and_move_to_another_assigned_warehouse(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $creator = User::factory()->create(['role' => UserRole::Operator]);
        $first = Warehouse::factory()->create();
        $second = Warehouse::factory()->create();
        $actor->warehouses()->attach([$first->id, $second->id]);
        $document = StockDocument::factory()->create([
            'warehouse_id' => $first->id,
            'created_by' => $creator->id,
            'external_reference' => 'OLD-REF',
        ]);
        $old = StockDocumentLine::factory()->create(['stock_document_id' => $document->id]);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $supplier = Supplier::factory()->create();
        $balance = InventoryBalance::factory()->create([
            'warehouse_id' => $second->id,
            'product_id' => $product->id,
            'quantity' => '3.500',
        ]);

        $updated = app(UpdateReceiptDraft::class)->handle($actor, $document, 1, $second->id, $supplier->id, null, [
            ['product_id' => $product->id, 'quantity' => '2.125'],
        ])->refresh();

        $this->assertSame($document->id, $updated->id);
        $this->assertSame($creator->id, $updated->created_by);
        $this->assertSame(StockDocumentType::Receipt, $updated->type);
        $this->assertSame(StockDocumentStatus::Draft, $updated->status);
        $this->assertSame(2, $updated->lock_version);
        $this->assertSame($second->id, $updated->warehouse_id);
        $this->assertSame($supplier->id, $updated->supplier_id);
        $this->assertNull($updated->external_reference);
        $this->assertDatabaseMissing('stock_document_lines', ['id' => $old->id]);
        $this->assertSame($product->id, $updated->lines()->sole()->product_id);
        $this->assertSame('2.125', $updated->lines()->sole()->quantity);
        $this->assertSame('3.500', $balance->refresh()->quantity);
        $this->assertDatabaseCount('inventory_balances', 1);
    }

    public function test_operator_can_update_and_delete_own_draft_in_current_scope(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Operator]);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $document = StockDocument::factory()->create([
            'warehouse_id' => $warehouse->id,
            'created_by' => $actor->id,
        ]);
        $product = Product::factory()->create();

        $updated = app(UpdateReceiptDraft::class)->handle($actor, $document, 1, $warehouse->id, $document->supplier_id, 'UPDATED', [
            ['product_id' => $product->id, 'quantity' => '3'],
        ]);

        $this->assertSame(2, $updated->lock_version);
        $this->assertDatabaseCount('stock_document_lines', 1);

        app(DeleteReceiptDraft::class)->handle($actor, $updated, 2);

        $this->assertDatabaseCount('stock_documents', 0);
        $this->assertDatabaseCount('stock_document_lines', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_draft_survives_creator_deactivation_and_eligible_manager_can_delete_it(): void
    {
        $manager = User::factory()->create(['role' => UserRole::Manager]);
        $creator = User::factory()->create(['role' => UserRole::Operator, 'is_active' => false]);
        $warehouse = Warehouse::factory()->create();
        $manager->warehouses()->attach($warehouse->id);
        $document = StockDocument::factory()->create([
            'warehouse_id' => $warehouse->id,
            'created_by' => $creator->id,
        ]);
        StockDocumentLine::factory()->create(['stock_document_id' => $document->id]);

        app(DeleteReceiptDraft::class)->handle($manager, $document, 1);

        $this->assertDatabaseCount('stock_documents', 0);
        $this->assertDatabaseCount('stock_document_lines', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public static function invalidLines(): array
    {
        return [
            'zero' => ['0', UnitOfMeasurement::Kilogram],
            'negative' => ['-0.1', UnitOfMeasurement::Kilogram],
            'fourth decimal' => ['1.1251', UnitOfMeasurement::Kilogram],
            'excess precision with trailing zero' => ['1.1250', UnitOfMeasurement::Kilogram],
            'fractional pieces' => ['2.001', UnitOfMeasurement::Piece],
            'overflow' => ['1000000000000.000', UnitOfMeasurement::Kilogram],
            'invalid syntax' => ['1e3', UnitOfMeasurement::Meter],
            'NaN' => ['NaN', UnitOfMeasurement::Liter],
            'float instead of string' => [1.125, UnitOfMeasurement::Kilogram],
        ];
    }

    #[DataProvider('invalidLines')]
    public function test_invalid_second_line_rejects_entire_draft_creation(mixed $quantity, UnitOfMeasurement $unit): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $supplier = Supplier::factory()->create();
        $first = Product::factory()->create();
        $second = Product::factory()->create(['unit' => $unit]);

        try {
            app(CreateReceiptDraft::class)->handle($actor, $warehouse->id, $supplier->id, null, [
                ['product_id' => $first->id, 'quantity' => '2'],
                ['product_id' => $second->id, 'quantity' => $quantity],
            ]);

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('lines.1.quantity', $exception->errors());
        }

        $this->assertDatabaseCount('stock_documents', 0);
        $this->assertDatabaseCount('stock_document_lines', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_duplicate_products_are_rejected_before_persistence(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $supplier = Supplier::factory()->create();
        $product = Product::factory()->create();

        try {
            app(CreateReceiptDraft::class)->handle($actor, $warehouse->id, $supplier->id, null, [
                ['product_id' => $product->id, 'quantity' => '1'],
                ['product_id' => $product->id, 'quantity' => '2'],
            ]);

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertTrue(isset($exception->errors()['lines.0.product_id']) || isset($exception->errors()['lines.1.product_id']));
        }

        $this->assertDatabaseCount('stock_documents', 0);
        $this->assertDatabaseCount('stock_document_lines', 0);
    }

    public static function invalidCatalogStates(): array
    {
        return [
            'inactive warehouse' => ['warehouse_id'],
            'archived supplier' => ['supplier_id'],
            'archived product' => ['lines.0.product_id'],
            'unknown supplier' => ['supplier_id', true],
            'unknown product' => ['lines.0.product_id', true],
        ];
    }

    #[DataProvider('invalidCatalogStates')]
    public function test_draft_creation_rejects_invalid_catalog_references(string $field, bool $missing = false): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create(['is_active' => $field !== 'warehouse_id']);
        $supplier = Supplier::factory()->create(['is_active' => $field !== 'supplier_id']);
        $product = Product::factory()->create(['is_active' => $field !== 'lines.0.product_id']);

        try {
            app(CreateReceiptDraft::class)->handle(
                $actor,
                $warehouse->id,
                $missing && $field === 'supplier_id' ? -1 : $supplier->id,
                null,
                [['product_id' => $missing && $field === 'lines.0.product_id' ? -1 : $product->id, 'quantity' => '1']],
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }

        $this->assertDatabaseCount('stock_documents', 0);
        $this->assertDatabaseCount('stock_document_lines', 0);
    }

    public function test_invalid_update_preserves_previous_header_lines_and_version(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->create(['external_reference' => 'ORIGINAL']);
        $oldLine = StockDocumentLine::factory()->create(['stock_document_id' => $document->id]);
        $first = Product::factory()->create();
        $second = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $supplier = Supplier::factory()->create();
        $warehouse = Warehouse::factory()->create();

        try {
            app(UpdateReceiptDraft::class)->handle($actor, $document, 1, $warehouse->id, $supplier->id, 'CHANGED', [
                ['product_id' => $first->id, 'quantity' => '1'],
                ['product_id' => $second->id, 'quantity' => '1.125'],
            ]);

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('lines.1.quantity', $exception->errors());
        }

        $this->assertSame('ORIGINAL', $document->refresh()->external_reference);
        $this->assertSame(1, $document->lock_version);
        $this->assertTrue($document->lines()->sole()->is($oldLine));
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_external_reference_length_is_validated(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $supplier = Supplier::factory()->create();

        try {
            app(CreateReceiptDraft::class)->handle($actor, $warehouse->id, $supplier->id, str_repeat('A', 256), []);

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('external_reference', $exception->errors());
        }

        $this->assertDatabaseCount('stock_documents', 0);
    }

    public function test_submitted_line_unit_cannot_override_current_product_unit(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $supplier = Supplier::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);

        try {
            app(CreateReceiptDraft::class)->handle($actor, $warehouse->id, $supplier->id, null, [
                ['product_id' => $product->id, 'quantity' => '1.125', 'unit' => 'kg'],
            ]);

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('stock_documents', 0);
            $this->assertDatabaseCount('stock_document_lines', 0);
        }
    }

    public function test_manager_cannot_create_draft_in_unassigned_warehouse(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $assigned = Warehouse::factory()->create();
        $hidden = Warehouse::factory()->create();
        $actor->warehouses()->attach($assigned->id);
        $supplier = Supplier::factory()->create();

        $this->expectException(AuthorizationException::class);

        app(CreateReceiptDraft::class)->handle($actor, $hidden->id, $supplier->id, null, []);
    }

    public function test_manager_cannot_move_draft_into_unassigned_warehouse(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $assigned = Warehouse::factory()->create();
        $hidden = Warehouse::factory()->create();
        $actor->warehouses()->attach($assigned->id);
        $document = StockDocument::factory()->create(['warehouse_id' => $assigned->id]);

        try {
            app(UpdateReceiptDraft::class)->handle($actor, $document, 1, $hidden->id, $document->supplier_id, null, []);

            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertSame($assigned->id, $document->refresh()->warehouse_id);
            $this->assertSame(1, $document->lock_version);
        }
    }

    public function test_manager_cannot_move_unassigned_draft_into_assigned_warehouse(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $assigned = Warehouse::factory()->create();
        $hidden = Warehouse::factory()->create();
        $actor->warehouses()->attach($assigned->id);
        $document = StockDocument::factory()->create(['warehouse_id' => $hidden->id]);

        $this->expectException(AuthorizationException::class);

        app(UpdateReceiptDraft::class)->handle($actor, $document, 1, $assigned->id, $document->supplier_id, null, []);
    }

    public static function mutationMethods(): array
    {
        return ['update' => ['update'], 'delete' => ['delete']];
    }

    #[DataProvider('mutationMethods')]
    public function test_operator_cannot_mutate_another_users_draft_even_in_assigned_warehouse(string $method): void
    {
        $actor = User::factory()->create(['role' => UserRole::Operator]);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $document = StockDocument::factory()->create(['warehouse_id' => $warehouse->id]);

        $this->expectException(AuthorizationException::class);

        $this->mutate($method, $actor, $document, 1);
    }

    #[DataProvider('mutationMethods')]
    public function test_revoked_assignment_prevents_mutating_previously_accessible_draft(string $method): void
    {
        $actor = User::factory()->create(['role' => UserRole::Operator]);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $document = StockDocument::factory()->create(['warehouse_id' => $warehouse->id, 'created_by' => $actor->id]);
        $actor->warehouses()->detach($warehouse->id);

        $this->expectException(AuthorizationException::class);

        $this->mutate($method, $actor, $document, 1);
    }

    #[DataProvider('mutationMethods')]
    public function test_posted_document_cannot_be_mutated_using_stale_draft_instance(string $method): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->create();
        DB::table('stock_documents')->where('id', $document->id)->update([
            'status' => 'posted',
            'lock_version' => 2,
            'posted_by' => $actor->id,
            'posted_at' => now(),
            'warehouse_code_snapshot' => $document->warehouse->code,
            'warehouse_name_snapshot' => $document->warehouse->name,
            'supplier_name_snapshot' => $document->supplier->name,
        ]);

        $this->expectException(AuthorizationException::class);

        $this->mutate($method, $actor, $document, 1);
    }

    #[DataProvider('mutationMethods')]
    public function test_stale_draft_version_is_rejected_without_overwriting_newer_data(string $method): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->create(['external_reference' => 'BEFORE']);
        $stale = StockDocument::query()->findOrFail($document->id);
        $newer = app(UpdateReceiptDraft::class)->handle($actor, $document, 1, $document->warehouse_id, $document->supplier_id, 'NEWER', []);
        $this->assertSame(2, $newer->lock_version);

        try {
            $this->mutate($method, $actor, $stale, 1);

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('lock_version', $exception->errors());
        }

        $this->assertSame('NEWER', $stale->refresh()->external_reference);
        $this->assertSame(2, $stale->lock_version);
        $this->assertDatabaseCount('stock_documents', 1);
    }

    #[DataProvider('mutationMethods')]
    public function test_receipt_actions_reject_issue_draft(string $method): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->issue()->create();

        try {
            if ($method === 'update') {
                app(UpdateReceiptDraft::class)->handle($actor, $document, 1, $document->warehouse_id, Supplier::factory()->create()->id, null, []);
            } else {
                app(DeleteReceiptDraft::class)->handle($actor, $document, 1);
            }

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('document', $exception->errors());
        }

        $this->assertSame(StockDocumentType::Issue, $document->refresh()->type);
        $this->assertSame(1, $document->lock_version);
    }

    private function mutate(string $method, User $actor, StockDocument $document, int $version): void
    {
        if ($method === 'update') {
            app(UpdateReceiptDraft::class)->handle($actor, $document, $version, $document->warehouse_id, $document->supplier_id, 'CHANGED', []);
        } else {
            app(DeleteReceiptDraft::class)->handle($actor, $document, $version);
        }
    }
}
