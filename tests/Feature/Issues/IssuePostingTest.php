<?php

namespace Tests\Feature\Issues;

use App\Actions\Issues\PostIssue;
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

class IssuePostingTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return [
            'administrator' => [UserRole::Admin, false],
            'assigned manager' => [UserRole::Manager, false],
            'operator own draft' => [UserRole::Operator, true],
            'operator colleagues draft' => [UserRole::Operator, false],
        ];
    }

    #[DataProvider('roles')]
    public function test_posting_two_lines_decreases_stock_and_preserves_exact_history(UserRole $role, bool $ownDraft): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-19 10:11:12'));
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $actor = User::factory()->create(['role' => $role]);
        $warehouse = Warehouse::factory()->create();
        if ($role !== UserRole::Admin) {
            $actor->warehouses()->attach($warehouse->id);
        }

        $kg = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $pcs = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $opening = $this->openStock($admin, $warehouse, [[$kg, '3.125'], [$pcs, '2.000']]);
        $document = StockDocument::factory()->issue()->create([
            'warehouse_id' => $warehouse->id,
            'created_by' => $ownDraft ? $actor->id : $admin->id,
            'reason' => 'Internal consumption',
            'external_reference' => 'REQ-001',
        ]);
        $kgLine = $this->line($document, $kg, '1.125');
        $pcsLine = $this->line($document, $pcs, '2.000');
        $creator = $document->created_by;

        DB::table('products')->where('id', $kg->id)->update(['name' => 'Current material']);
        DB::table('warehouses')->where('id', $warehouse->id)->update(['name' => 'Current warehouse']);

        $posted = app(PostIssue::class)->handle($actor, $document, 1)->refresh();

        $this->assertSame($document->id, $posted->id);
        $this->assertSame(StockDocumentType::Issue, $posted->type);
        $this->assertSame(StockDocumentStatus::Posted, $posted->status);
        $this->assertSame(2, $posted->lock_version);
        $this->assertSame($creator, $posted->created_by);
        $this->assertSame($actor->id, $posted->posted_by);
        $this->assertSame('2026-12-19 10:11:12', $posted->posted_at->format('Y-m-d H:i:s'));
        $this->assertSame('Internal consumption', $posted->reason);
        $this->assertSame('REQ-001', $posted->external_reference);
        $this->assertNull($posted->supplier_id);
        $this->assertNull($posted->supplier_name_snapshot);
        $this->assertSame($warehouse->code, $posted->warehouse_code_snapshot);
        $this->assertSame('Current warehouse', $posted->warehouse_name_snapshot);
        $this->assertSame('Current material', $kgLine->refresh()->product_name_snapshot);
        $this->assertSame($kg->sku, $kgLine->product_sku_snapshot);
        $this->assertSame($pcs->name, $pcsLine->refresh()->product_name_snapshot);
        $this->assertSame($pcs->sku, $pcsLine->product_sku_snapshot);

        foreach ([[$kgLine, $kg, '1.125', '2.000'], [$pcsLine, $pcs, '2.000', '0.000']] as [$line, $product, $quantity, $expected]) {
            $movement = StockMovement::query()->where('stock_document_line_id', $line->id)->sole();
            $this->assertSame('-'.$quantity, $movement->quantity_delta);
            $this->assertSame(StockMovementType::Issue, $movement->type);
            $this->assertSame($product->unit, $movement->unit);
            $this->assertSame($product->id, $movement->product_id);
            $this->assertSame($warehouse->id, $movement->warehouse_id);
            $this->assertSame($posted->id, $movement->stock_document_id);
            $this->assertSame($actor->id, $movement->actor_id);
            $this->assertEquals($posted->posted_at, $movement->occurred_at);
            $this->assertSame($quantity, $line->refresh()->quantity);
            $this->assertReconciled($warehouse, $product, $expected);
        }

        $this->assertDatabaseCount('inventory_balances', 2);
        $this->assertDatabaseCount('stock_movements', 4);
        $this->assertSame(StockDocumentStatus::Posted, $opening->refresh()->status);
        $this->assertFalse(Gate::forUser($actor)->allows('update', $posted));
        $this->assertFalse(Gate::forUser($actor)->allows('delete', $posted));
    }

    public function test_insufficient_second_line_rejects_entire_issue_and_reports_available_and_requested(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $first = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $second = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $this->openStock($actor, $warehouse, [[$first, '5.000'], [$second, '1.125']]);
        $document = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $this->line($document, $first, '4.000');
        $this->line($document, $second, '1.126');
        $original = StockMovement::query()->orderBy('id')->pluck('quantity_delta', 'id')->all();

        $errors = $this->postingErrors($actor, $document, 1);
        $this->assertArrayHasKey('lines.1.quantity', $errors);
        $this->assertStringContainsString('Insufficient stock', $errors['lines.1.quantity'][0]);
        $this->assertStringContainsString('1.125 kg', $errors['lines.1.quantity'][0]);
        $this->assertStringContainsString('1.126 kg', $errors['lines.1.quantity'][0]);

        $this->assertUnposted($document, movements: 2, balances: 2);
        $this->assertReconciled($warehouse, $first, '5.000');
        $this->assertReconciled($warehouse, $second, '1.125');
        $this->assertSame($original, StockMovement::query()->orderBy('id')->pluck('quantity_delta', 'id')->all());
    }

    public function test_missing_balance_counts_as_zero_and_other_warehouse_stock_cannot_be_spent(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $otherWarehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $this->openStock($actor, $otherWarehouse, [[$product, '10.000']]);
        $document = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $this->line($document, $product, '1.000');

        $errors = $this->postingErrors($actor, $document, 1);
        $this->assertStringContainsString('0.000 pcs', $errors['lines.0.quantity'][0]);
        $this->assertUnposted($document, movements: 1, balances: 1);
        $this->assertDatabaseMissing('inventory_balances', ['warehouse_id' => $warehouse->id, 'product_id' => $product->id]);
        $this->assertReconciled($otherWarehouse, $product, '10.000');
    }

    public function test_existing_zero_balance_stays_zero_and_repeated_issue_is_rejected(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $this->openStock($actor, $warehouse, [[$product, '1.000']]);

        $first = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $this->line($first, $product, '1.000');
        app(PostIssue::class)->handle($actor, $first, 1);

        $second = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $this->line($second, $product, '1.000');
        $errors = $this->postingErrors($actor, $second, 1);

        $this->assertStringContainsString('0.000 pcs', $errors['lines.0.quantity'][0]);
        $this->assertUnposted($second, movements: 2, balances: 1);
        $this->assertReconciled($warehouse, $product, '0.000');
    }

    public function test_large_decimal_quantities_are_subtracted_without_float_rounding(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $this->openStock($actor, $warehouse, [[$product, '999999999999.999']]);
        $document = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $this->line($document, $product, '999999999999.998');

        app(PostIssue::class)->handle($actor, $document, 1);

        $this->assertReconciled($warehouse, $product, '0.001');
        $this->assertSame('-999999999999.998', StockMovement::query()->where('stock_document_id', $document->id)->sole()->quantity_delta);
    }

    public function test_replay_returns_conflict_and_does_not_spend_twice(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create();
        $this->openStock($actor, $warehouse, [[$product, '5.000']]);
        $document = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $this->line($document, $product, '2.000');

        app(PostIssue::class)->handle($actor, $document, 1);

        $this->assertArrayHasKey('document', $this->postingErrors($actor, $document, 1));
        $this->assertArrayHasKey('document', $this->postingErrors($actor, $document->refresh(), 2));
        $this->assertSame(StockDocumentStatus::Posted, $document->refresh()->status);
        $this->assertSame(2, $document->lock_version);
        $this->assertReconciled($warehouse, $product, '3.000');
        $this->assertDatabaseCount('stock_movements', 2);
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
    public function test_current_authorization_prevents_posting_using_stale_actor(UserRole $role, string $state): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $document = StockDocument::factory()->issue()->create();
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

        try {
            app(PostIssue::class)->handle($actor, $document, 1);
            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertUnposted($document);
        }
    }

    public static function invalidCatalogStates(): array
    {
        return [
            'inactive warehouse' => ['warehouse_id'],
            'archived second product' => ['lines.1.product_id'],
            'changed unit on second product' => ['lines.1.unit'],
        ];
    }

    #[DataProvider('invalidCatalogStates')]
    public function test_catalog_is_revalidated_and_stock_is_preserved(string $field): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $first = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $second = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $this->openStock($actor, $warehouse, [[$first, '5.000']]);
        $document = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $this->line($document, $first, '1.125');
        $this->line($document, $second, '2.000');
        $document->load(['warehouse', 'lines.product']);

        match ($field) {
            'warehouse_id' => DB::table('warehouses')->where('id', $warehouse->id)->update(['is_active' => false]),
            'lines.1.product_id' => DB::table('products')->where('id', $second->id)->update(['is_active' => false]),
            'lines.1.unit' => DB::table('products')->where('id', $second->id)->update(['unit' => 'pcs']),
        };

        $this->assertArrayHasKey($field, $this->postingErrors($actor, $document, 1));
        $this->assertUnposted($document, movements: 1, balances: 1);
        $this->assertReconciled($warehouse, $first, '5.000');
    }

    public function test_empty_draft_cannot_be_posted(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->issue()->create();

        $this->assertArrayHasKey('lines', $this->postingErrors($actor, $document, 1));
        $this->assertUnposted($document);
    }

    public function test_reason_must_still_be_valid_at_posting_time(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        // PostgreSQL btrim() permits a tab; the operational boundary rejects a whitespace-only reason.
        $document = StockDocument::factory()->issue()->create(['reason' => "\t"]);
        $this->line($document, Product::factory()->create(), '1.000');

        $this->assertArrayHasKey('reason', $this->postingErrors($actor, $document, 1));
        $this->assertUnposted($document);
    }

    public function test_wrong_document_type_is_rejected(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->create();
        $this->line($document, Product::factory()->create(), '1.000');

        $this->assertArrayHasKey('document', $this->postingErrors($actor, $document, 1));
        $this->assertUnposted($document);
        $this->assertSame(StockDocumentType::Receipt, $document->type);
    }

    public function test_stale_reviewed_version_prevents_posting(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->issue()->create();
        $this->line($document, Product::factory()->create(), '1.000');
        DB::table('stock_documents')->where('id', $document->id)->update(['lock_version' => 2]);

        $this->assertArrayHasKey('lock_version', $this->postingErrors($actor, $document, 1));
        $this->assertUnposted($document, version: 2);
    }

    public function test_reversed_document_cannot_be_posted_again(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->issue()->reversed()->create();

        $this->assertArrayHasKey('document', $this->postingErrors($actor, $document, 3));
        $this->assertSame(StockDocumentStatus::Reversed, $document->refresh()->status);
        $this->assertSame(3, $document->lock_version);
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_out_of_scope_actor_cannot_learn_already_posted_status(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Operator]);
        $document = StockDocument::factory()->issue()->posted()->create();

        $this->expectException(AuthorizationException::class);

        app(PostIssue::class)->handle($actor, $document, 2);
    }

    public function test_unexpected_database_failure_rolls_back_both_decrements(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $first = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $second = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $this->openStock($actor, $warehouse, [[$first, '5.125'], [$second, '2.000']]);
        $document = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $this->line($document, $first, '1.125');
        $this->line($document, $second, '0.001');

        // Existing receipt movements satisfy this test-only check.
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_test_reject_issue CHECK (type <> 'issue' OR product_id <> ".(int) $second->id.')');

        try {
            app(PostIssue::class)->handle($actor, $document, 1);
            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', (string) $exception->getCode());
        }

        $this->assertUnposted($document, movements: 2, balances: 2);
        $this->assertReconciled($warehouse, $first, '5.125');
        $this->assertReconciled($warehouse, $second, '2.000');
    }

    public function test_shared_lock_is_first_data_query_and_is_acquired_inside_transaction(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create();
        $this->openStock($actor, $warehouse, [[$product, '5.000']]);
        $document = StockDocument::factory()->issue()->create(['warehouse_id' => $warehouse->id]);
        $this->line($document, $product, '1.000');
        $outerLevel = DB::transactionLevel();
        $queries = [];

        DB::listen(static function (QueryExecuted $event) use (&$queries): void {
            $queries[] = [
                'sql' => strtolower($event->sql),
                'bindings' => $event->bindings,
                'level' => $event->connection->transactionLevel(),
            ];
        });

        app(PostIssue::class)->handle($actor, $document, 1);

        $dataQueries = array_values(array_filter(
            $queries,
            static fn (array $query): bool => preg_match('/^(savepoint|release savepoint|begin|commit|rollback)\b/', trim($query['sql'])) !== 1,
        ));
        $this->assertNotEmpty($dataQueries);
        $this->assertStringContainsString('pg_advisory_xact_lock', $dataQueries[0]['sql']);
        $this->assertContains(1001, array_map('intval', $dataQueries[0]['bindings']));
        $this->assertGreaterThan($outerLevel, $dataQueries[0]['level']);
        $this->assertSame($outerLevel, DB::transactionLevel());
    }

    /** @param list<array{Product, string}> $items */
    private function openStock(User $actor, Warehouse $warehouse, array $items): StockDocument
    {
        $receipt = StockDocument::factory()->create(['warehouse_id' => $warehouse->id]);

        foreach ($items as [$product, $quantity]) {
            $this->line($receipt, $product, $quantity);
        }

        return app(PostReceipt::class)->handle($actor, $receipt, 1);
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

    private function postingErrors(User $actor, StockDocument $document, int $version): array
    {
        try {
            app(PostIssue::class)->handle($actor, $document, $version);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            return $exception->errors();
        }
    }

    private function assertReconciled(Warehouse $warehouse, Product $product, string $expected): void
    {
        $balance = InventoryBalance::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)
            ->sole();

        $sum = DB::table('stock_movements')
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)
            ->selectRaw('CAST(SUM(quantity_delta) AS TEXT) AS total')
            ->value('total');

        $this->assertSame($expected, $balance->quantity);
        $this->assertSame($expected, $sum);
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
