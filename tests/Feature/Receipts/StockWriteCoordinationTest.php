<?php

namespace Tests\Feature\Receipts;

use App\Actions\Products\ArchiveProduct;
use App\Actions\Products\ReactivateProduct;
use App\Actions\Products\UpdateProduct;
use App\Actions\Receipts\CreateReceiptDraft;
use App\Actions\Receipts\DeleteReceiptDraft;
use App\Actions\Receipts\UpdateReceiptDraft;
use App\Actions\Suppliers\ArchiveSupplier;
use App\Actions\Suppliers\ReactivateSupplier;
use App\Actions\Suppliers\UpdateSupplier;
use App\Actions\Warehouses\AssignWarehouse;
use App\Actions\Warehouses\DeactivateWarehouse;
use App\Actions\Warehouses\ReactivateWarehouse;
use App\Actions\Warehouses\RemoveWarehouseAssignment;
use App\Actions\Warehouses\UpdateWarehouse;
use App\Enums\UserRole;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StockWriteCoordinationTest extends TestCase
{
    use RefreshDatabase;

    public static function participatingActions(): array
    {
        $actions = [
            'archive-product',
            'reactivate-product',
            'update-product',
            'archive-supplier',
            'reactivate-supplier',
            'update-supplier',
            'deactivate-warehouse',
            'reactivate-warehouse',
            'update-warehouse',
            'assign-warehouse',
            'remove-assignment',
            'create-draft',
            'update-draft',
            'delete-draft',
        ];

        return array_combine($actions, array_map(static fn (string $action): array => [$action], $actions));
    }

    #[DataProvider('participatingActions')]
    public function test_mutation_acquires_shared_transaction_lock_before_any_data_query(string $operation): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $target = User::factory()->create(['role' => UserRole::Operator]);
        $product = Product::factory()->create(['is_active' => $operation !== 'reactivate-product']);
        $supplier = Supplier::factory()->create(['is_active' => $operation !== 'reactivate-supplier']);
        $warehouse = Warehouse::factory()->create(['is_active' => $operation !== 'reactivate-warehouse']);
        $document = StockDocument::factory()->create([
            'warehouse_id' => $warehouse->id,
            'supplier_id' => $supplier->id,
        ]);

        if ($operation === 'remove-assignment') {
            $target->warehouses()->attach($warehouse->id);
        }

        $outerLevel = DB::transactionLevel();
        $queries = [];

        DB::listen(static function (QueryExecuted $event) use (&$queries): void {
            $queries[] = [
                'sql' => strtolower($event->sql),
                'bindings' => $event->bindings,
                'level' => $event->connection->transactionLevel(),
            ];
        });

        match ($operation) {
            'archive-product' => app(ArchiveProduct::class)->handle($actor, $product),
            'reactivate-product' => app(ReactivateProduct::class)->handle($actor, $product),
            'update-product' => app(UpdateProduct::class)->handle($actor, $product, $product->category_id, 'Updated product', null, $product->unit->value),
            'archive-supplier' => app(ArchiveSupplier::class)->handle($actor, $supplier),
            'reactivate-supplier' => app(ReactivateSupplier::class)->handle($actor, $supplier),
            'update-supplier' => app(UpdateSupplier::class)->handle($actor, $supplier, 'Updated supplier', null, null, null, null),
            'deactivate-warehouse' => app(DeactivateWarehouse::class)->handle($actor, $warehouse),
            'reactivate-warehouse' => app(ReactivateWarehouse::class)->handle($actor, $warehouse),
            'update-warehouse' => app(UpdateWarehouse::class)->handle($actor, $warehouse, 'Updated warehouse', 'Updated address'),
            'assign-warehouse' => app(AssignWarehouse::class)->handle($actor, $target, $warehouse),
            'remove-assignment' => app(RemoveWarehouseAssignment::class)->handle($actor, $target, $warehouse),
            'create-draft' => app(CreateReceiptDraft::class)->handle($actor, $warehouse->id, $supplier->id, null, []),
            'update-draft' => app(UpdateReceiptDraft::class)->handle($actor, $document, 1, $warehouse->id, $supplier->id, 'UPDATED', []),
            'delete-draft' => app(DeleteReceiptDraft::class)->handle($actor, $document, 1),
        };

        // SAVEPOINT/transaction control may be reported by the driver; ignore it,
        // but do not ignore authorization, model reads or mutations before the lock.
        $dataQueries = array_values(array_filter(
            $queries,
            static fn (array $query): bool => preg_match('/^(savepoint|release savepoint|begin|commit|rollback)\b/', trim($query['sql'])) !== 1,
        ));

        $this->assertNotEmpty($dataQueries);
        $first = $dataQueries[0];
        $this->assertStringContainsString('pg_advisory_xact_lock', $first['sql']);
        $this->assertTrue(
            in_array(1001, array_map('intval', $first['bindings']), true)
            || str_contains($first['sql'], 'pg_advisory_xact_lock(1001)'),
            'All participating writes must use the existing advisory key 1001.',
        );
        $this->assertGreaterThan($outerLevel, $first['level'], 'The action itself must open a transaction before locking.');
        $this->assertSame($outerLevel, DB::transactionLevel());
    }
}
