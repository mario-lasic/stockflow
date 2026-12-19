<?php

namespace Tests\Feature\Receipts;

use App\Actions\Receipts\PostReceipt;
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
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReceiptPostingTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return [
            'administrator' => [UserRole::Admin],
            'assigned manager' => [UserRole::Manager],
            'assigned operator posting colleagues draft' => [UserRole::Operator],
        ];
    }

    #[DataProvider('roles')]
    public function test_authorized_actor_posts_two_lines_with_exact_balances_movements_and_snapshots(UserRole $role): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-19 10:11:12'));
        $actor = User::factory()->create(['role' => $role]);
        $document = StockDocument::factory()->create(['external_reference' => 'DEL-POST-01']);
        $warehouse = $document->warehouse;
        $supplier = $document->supplier;
        $creator = $document->created_by;

        if ($role !== UserRole::Admin) {
            $actor->warehouses()->attach($warehouse->id);
        }

        $kg = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $pcs = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $kgLine = $this->line($document, $kg, '1.125');
        $pcsLine = $this->line($document, $pcs, '2.000');
        $existing = InventoryBalance::factory()->create([
            'product_id' => $pcs->id,
            'warehouse_id' => $warehouse->id,
        ]);

        // Catalog labels are live in drafts and captured at the actual posting.
        DB::table('products')->where('id', $kg->id)->update(['name' => 'Updated material']);
        DB::table('warehouses')->where('id', $warehouse->id)->update(['name' => 'Updated warehouse']);
        DB::table('suppliers')->where('id', $supplier->id)->update(['name' => 'Updated supplier']);

        $this->assertTrue(Gate::forUser($actor)->allows('post', $document));
        $posted = app(PostReceipt::class)->handle($actor, $document, 1)->refresh();

        $this->assertSame($document->id, $posted->id);
        $this->assertSame(StockDocumentType::Receipt, $posted->type);
        $this->assertSame(StockDocumentStatus::Posted, $posted->status);
        $this->assertSame(2, $posted->lock_version);
        $this->assertSame($creator, $posted->created_by);
        $this->assertNotSame($creator, $posted->posted_by);
        $this->assertSame($actor->id, $posted->posted_by);
        $this->assertSame('2026-12-19 10:11:12', $posted->posted_at->format('Y-m-d H:i:s'));
        $this->assertSame('DEL-POST-01', $posted->external_reference);
        $this->assertSame($warehouse->code, $posted->warehouse_code_snapshot);
        $this->assertSame('Updated warehouse', $posted->warehouse_name_snapshot);
        $this->assertSame('Updated supplier', $posted->supplier_name_snapshot);
        $this->assertSame('Updated material', $kgLine->refresh()->product_name_snapshot);
        $this->assertSame($kg->sku, $kgLine->product_sku_snapshot);
        $this->assertSame($pcs->name, $pcsLine->refresh()->product_name_snapshot);
        $this->assertSame($pcs->sku, $pcsLine->product_sku_snapshot);

        $this->assertDatabaseCount('inventory_balances', 2);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseCount('inventory_minimums', 0);
        $this->assertSame('2.000', $existing->refresh()->quantity);

        foreach ([[$kgLine, $kg, '1.125'], [$pcsLine, $pcs, '2.000']] as [$line, $product, $quantity]) {
            $balance = InventoryBalance::query()
                ->where('product_id', $product->id)
                ->where('warehouse_id', $warehouse->id)
                ->sole();
            $movement = StockMovement::query()->where('stock_document_line_id', $line->id)->sole();

            $this->assertSame($quantity, $balance->quantity);
            $this->assertSame($quantity, $movement->quantity_delta);
            $this->assertSame(StockMovementType::Receipt, $movement->type);
            $this->assertSame($product->unit, $movement->unit);
            $this->assertSame($product->id, $movement->product_id);
            $this->assertSame($warehouse->id, $movement->warehouse_id);
            $this->assertSame($posted->id, $movement->stock_document_id);
            $this->assertSame($actor->id, $movement->actor_id);
            $this->assertEquals($posted->posted_at, $movement->occurred_at);
            $this->assertSame($quantity, $line->quantity);
        }

        $this->assertFalse(Gate::forUser($actor)->allows('update', $posted));
        $this->assertFalse(Gate::forUser($actor)->allows('delete', $posted));
    }

    public function test_two_posted_receipts_accumulate_exactly_and_reconcile_per_warehouse(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $otherWarehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);

        foreach ([[$warehouse, '0.100'], [$warehouse, '0.200'], [$otherWarehouse, '1.125']] as [$target, $quantity]) {
            $document = StockDocument::factory()->create(['warehouse_id' => $target->id]);
            $this->line($document, $product, $quantity);
            app(PostReceipt::class)->handle($actor, $document, 1);
        }

        $this->assertDatabaseCount('stock_movements', 3);
        $this->assertDatabaseCount('inventory_balances', 2);

        foreach ([[$warehouse, '0.300'], [$otherWarehouse, '1.125']] as [$target, $expected]) {
            $balance = InventoryBalance::query()
                ->where('warehouse_id', $target->id)
                ->where('product_id', $product->id)
                ->sole();

            $sum = DB::table('stock_movements')
                ->where('warehouse_id', $target->id)
                ->where('product_id', $product->id)
                ->selectRaw('CAST(SUM(quantity_delta) AS TEXT) AS total')
                ->value('total');

            $this->assertSame($expected, $balance->quantity);
            $this->assertSame($expected, $sum);
        }
    }

    public function test_shared_advisory_lock_is_acquired_before_reading_document(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->create();
        $this->line($document, Product::factory()->create(), '1.000');
        $queries = [];

        DB::listen(static function (QueryExecuted $event) use (&$queries): void {
            $queries[] = ['sql' => strtolower($event->sql), 'bindings' => $event->bindings];
        });

        app(PostReceipt::class)->handle($actor, $document, 1);

        $lockIndex = null;
        $documentIndex = null;

        foreach ($queries as $index => $query) {
            if ($lockIndex === null && str_contains($query['sql'], 'pg_advisory_xact_lock')) {
                $lockIndex = $index;
                $this->assertTrue(
                    in_array(1001, array_map('intval', $query['bindings']), true)
                    || str_contains($query['sql'], 'pg_advisory_xact_lock(1001)'),
                );
            }
            if ($documentIndex === null && str_contains($query['sql'], 'stock_documents')) {
                $documentIndex = $index;
            }
        }

        $this->assertNotNull($lockIndex, 'Posting must participate in the existing shared advisory lock.');
        $this->assertNotNull($documentIndex);
        $this->assertLessThan($documentIndex, $lockIndex, 'Acquire the shared lock before reading the document.');
    }

    public static function deniedAccess(): array
    {
        return [
            'manager outside scope' => [UserRole::Manager, 'unassigned'],
            'operator outside scope' => [UserRole::Operator, 'unassigned'],
            'assignment revoked' => [UserRole::Operator, 'revoked'],
            'administrator demoted without assignment' => [UserRole::Admin, 'demoted'],
            'administrator deactivated' => [UserRole::Admin, 'inactive'],
            'administrator verification revoked' => [UserRole::Admin, 'unverified'],
        ];
    }

    #[DataProvider('deniedAccess')]
    public function test_current_ineligible_actor_cannot_post_using_a_stale_model(UserRole $role, string $state): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $document = StockDocument::factory()->create();
        $this->line($document, Product::factory()->create(), '1.000');

        if ($state === 'revoked') {
            $actor->warehouses()->attach($document->warehouse_id);
            $this->assertTrue(Gate::forUser($actor)->allows('post', $document));
            $actor->warehouses()->detach($document->warehouse_id);
        }
        if ($state === 'demoted') {
            DB::table('users')->where('id', $actor->id)->update(['role' => 'operator']);
        }
        if ($state === 'inactive') {
            DB::table('users')->where('id', $actor->id)->update(['is_active' => false]);
        }
        if ($state === 'unverified') {
            DB::table('users')->where('id', $actor->id)->update(['email_verified_at' => null]);
        }

        $this->assertFalse(Gate::forUser($actor)->allows('post', $document));

        try {
            app(PostReceipt::class)->handle($actor, $document, 1);
            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertUnposted($document);
        }
    }

    public function test_posting_can_continue_after_original_creator_is_deactivated(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Operator]);
        $creator = User::factory()->create(['is_active' => false]);
        $document = StockDocument::factory()->create(['created_by' => $creator->id]);
        $actor->warehouses()->attach($document->warehouse_id);
        $this->line($document, Product::factory()->create(), '1.000');

        $posted = app(PostReceipt::class)->handle($actor, $document, 1)->refresh();

        $this->assertSame(StockDocumentStatus::Posted, $posted->status);
        $this->assertSame($creator->id, $posted->created_by);
        $this->assertSame($actor->id, $posted->posted_by);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public static function invalidCatalogStates(): array
    {
        return [
            'inactive warehouse' => ['warehouse_id'],
            'archived supplier' => ['supplier_id'],
            'archived second product' => ['lines.1.product_id'],
            'changed unit on second product' => ['lines.1.unit'],
        ];
    }

    #[DataProvider('invalidCatalogStates')]
    public function test_posting_revalidates_current_catalog_state_and_rolls_back_every_line(string $field): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->create();
        $first = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $second = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $this->line($document, $first, '1.125');
        $this->line($document, $second, '2.000');
        $document->load(['warehouse', 'supplier', 'lines.product']);

        match ($field) {
            'warehouse_id' => DB::table('warehouses')->where('id', $document->warehouse_id)->update(['is_active' => false]),
            'supplier_id' => DB::table('suppliers')->where('id', $document->supplier_id)->update(['is_active' => false]),
            'lines.1.product_id' => DB::table('products')->where('id', $second->id)->update(['is_active' => false]),
            'lines.1.unit' => DB::table('products')->where('id', $second->id)->update(['unit' => 'pcs']),
        };

        $this->assertPostingValidationError($actor, $document, 1, $field);
        $this->assertUnposted($document);
    }

    public function test_empty_draft_cannot_be_posted(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->create();

        $this->assertPostingValidationError($actor, $document, 1, 'lines');

        $this->assertUnposted($document);
    }

    public function test_receipt_posting_cannot_operate_on_an_issue_document(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->issue()->create();
        $this->line($document, Product::factory()->create(), '1.000');

        $this->assertPostingValidationError($actor, $document, 1, 'document');

        $this->assertUnposted($document);
        $this->assertSame(StockDocumentType::Issue, $document->type);
    }

    public function test_posting_requires_the_current_reviewed_draft_version(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->create();
        $this->line($document, Product::factory()->create(), '1.000');
        DB::table('stock_documents')->where('id', $document->id)->update(['lock_version' => 2]);

        $this->assertPostingValidationError($actor, $document, 1, 'lock_version');

        $this->assertUnposted($document, version: 2);
    }

    public function test_repeat_posting_returns_document_conflict_and_does_not_duplicate_effects(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->create();
        $this->line($document, Product::factory()->create(), '2.000');
        $stale = StockDocument::query()->whereKey($document->id)->firstOrFail();

        app(PostReceipt::class)->handle($actor, $document, 1);

        // A replay of the original request is already applied, not merely a stale draft edit.
        $this->assertPostingValidationError($actor, $stale, 1, 'document');
        $this->assertPostingValidationError($actor, $document->refresh(), 2, 'document');

        $this->assertSame(StockDocumentStatus::Posted, $document->refresh()->status);
        $this->assertSame(2, $document->lock_version);
        $this->assertSame('2.000', InventoryBalance::query()->sole()->quantity);
        $this->assertSame('2.000', StockMovement::query()->sole()->quantity_delta);
    }

    public function test_reversed_document_cannot_be_posted_again(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->reversed()->create();

        $this->assertPostingValidationError($actor, $document, 3, 'document');

        $this->assertSame(StockDocumentStatus::Reversed, $document->refresh()->status);
        $this->assertSame(3, $document->lock_version);
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_out_of_scope_actor_cannot_learn_already_posted_status(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Operator]);
        $document = StockDocument::factory()->posted()->create();

        $this->expectException(AuthorizationException::class);

        app(PostReceipt::class)->handle($actor, $document, 2);
    }

    public function test_overflow_on_second_line_preserves_existing_ledger_balance_and_original_draft(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $first = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $second = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);

        $openingReceipt = StockDocument::factory()->create(['warehouse_id' => $warehouse->id]);
        $this->line($openingReceipt, $second, '999999999999.999');
        app(PostReceipt::class)->handle($actor, $openingReceipt, 1);
        $originalMovement = StockMovement::query()->sole();

        $draft = StockDocument::factory()->create(['warehouse_id' => $warehouse->id]);
        $this->line($draft, $first, '1.125');
        $this->line($draft, $second, '0.001');

        $this->assertPostingValidationError($actor, $draft, 1, 'lines.1.quantity');

        $this->assertUnposted($draft, movements: 1, balances: 1);
        $this->assertSame('999999999999.999', InventoryBalance::query()->sole()->quantity);
        $this->assertTrue(StockMovement::query()->sole()->is($originalMovement));
        $this->assertSame($openingReceipt->id, $originalMovement->stock_document_id);
    }

    public function test_unexpected_database_failure_on_second_movement_rolls_back_all_changes(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->create();
        $first = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $second = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $this->line($document, $first, '1.125');
        $this->line($document, $second, '0.001');

        // Test-only constraint: force a database failure specifically on the second movement.
        // PostgreSQL rolls back this DDL with the outer RefreshDatabase test transaction.
        DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_test_reject_second_product CHECK (product_id <> '.(int) $second->id.')');

        try {
            app(PostReceipt::class)->handle($actor, $document, 1);
            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', (string) $exception->getCode());
        }

        $this->assertUnposted($document);
    }

    private function line(StockDocument $document, Product $product, string $quantity): StockDocumentLine
    {
        return StockDocumentLine::factory()->create([
            'stock_document_id' => $document->id,
            'product_id' => $product->id,
            'unit' => $product->unit,
            'quantity' => $quantity,
        ]);
    }

    private function assertPostingValidationError(User $actor, StockDocument $document, int $version, string $field): void
    {
        try {
            app(PostReceipt::class)->handle($actor, $document, $version);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    private function assertUnposted(StockDocument $document, int $version = 1, int $movements = 0, int $balances = 0): void
    {
        $document->refresh();
        $this->assertSame(StockDocumentStatus::Draft, $document->status);
        $this->assertSame($version, $document->lock_version);
        $this->assertNull($document->posted_by);
        $this->assertNull($document->posted_at);
        $this->assertNull($document->warehouse_code_snapshot);
        $this->assertNull($document->warehouse_name_snapshot);
        $this->assertNull($document->supplier_name_snapshot);

        foreach ($document->lines()->get() as $line) {
            $this->assertNull($line->product_sku_snapshot);
            $this->assertNull($line->product_name_snapshot);
        }

        $this->assertDatabaseCount('stock_movements', $movements);
        $this->assertDatabaseCount('inventory_balances', $balances);
    }
}
