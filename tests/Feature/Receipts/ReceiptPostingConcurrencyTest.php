<?php

namespace Tests\Feature\Receipts;

use App\Actions\Products\ArchiveProduct;
use App\Actions\Products\UpdateProduct;
use App\Actions\Receipts\PostReceipt;
use App\Actions\Suppliers\ArchiveSupplier;
use App\Actions\Users\DeactivateUser;
use App\Actions\Warehouses\DeactivateWarehouse;
use App\Actions\Warehouses\RemoveWarehouseAssignment;
use App\Enums\StockDocumentStatus;
use App\Enums\UnitOfMeasurement;
use App\Enums\UserRole;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\Concurrency\AdvisoryLockBarrier;
use Tests\Support\Concurrency\WorkerProcess;
use Tests\TestCase;

class ReceiptPostingConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_two_concurrent_submissions_of_same_draft_apply_only_one_effect(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $receipt = $this->draft($product, $warehouse, '1.125');
        $worker = WorkerProcess::create('stock-operation.php', ['post', (string) $actor->id, (string) $receipt->id, '1'], timeout: 30);

        $result = $this->race(
            fn () => app(PostReceipt::class)->handle($actor, $receipt, 1),
            $worker,
            expectedExit: 2,
        );

        $this->assertSame('rejected', $result['status']);
        $this->assertSame('validation', $result['reason']);
        $this->assertContains('document', $result['fields']);
        $this->assertSame(StockDocumentStatus::Posted, $receipt->refresh()->status);
        $this->assertSame(2, $receipt->lock_version);
        $this->assertStock('1.125', 1);
    }

    public function test_two_concurrent_first_receipts_for_same_pair_preserve_both_increases(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $first = $this->draft($product, $warehouse, '1.125');
        $second = $this->draft($product, $warehouse, '2.250');
        $worker = WorkerProcess::create('stock-operation.php', ['post', (string) $actor->id, (string) $second->id, '1'], timeout: 30);

        $this->assertDatabaseCount('inventory_balances', 0);
        $result = $this->race(fn () => app(PostReceipt::class)->handle($actor, $first, 1), $worker, expectedExit: 0);

        $this->assertSame('success', $result['status']);
        $this->assertSame(StockDocumentStatus::Posted, $first->refresh()->status);
        $this->assertSame(StockDocumentStatus::Posted, $second->refresh()->status);
        $this->assertStock('3.375', 2);
    }

    public static function stockAndMutationOrders(): array
    {
        $result = [];

        foreach ([
            'archive-product',
            'deactivate-warehouse',
            'archive-supplier',
            'update-unit',
            'remove-assignment',
            'deactivate-user',
        ] as $mutation) {
            $result[$mutation.' commits before posting'] = [$mutation, false];
            $result['posting commits before '.$mutation] = [$mutation, true];
        }

        return $result;
    }

    #[DataProvider('stockAndMutationOrders')]
    public function test_posting_and_catalog_or_access_mutations_follow_serialized_commit_order(string $mutation, bool $postFirst): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $poster = User::factory()->create(['role' => UserRole::Operator]);
        $warehouse = Warehouse::factory()->create();
        $poster->warehouses()->attach($warehouse->id);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $document = $this->draft($product, $warehouse, '1.125');
        $supplier = $document->supplier;

        $mutate = match ($mutation) {
            'archive-product' => fn () => app(ArchiveProduct::class)->handle($admin, $product),
            'deactivate-warehouse' => fn () => app(DeactivateWarehouse::class)->handle($admin, $warehouse),
            'archive-supplier' => fn () => app(ArchiveSupplier::class)->handle($admin, $supplier),
            'update-unit' => fn () => app(UpdateProduct::class)->handle($admin, $product, $product->category_id, $product->name, $product->description, 'pcs'),
            'remove-assignment' => fn () => app(RemoveWarehouseAssignment::class)->handle($admin, $poster, $warehouse),
            'deactivate-user' => fn () => app(DeactivateUser::class)->handle($admin, $poster),
        };

        $resourceId = match ($mutation) {
            'archive-product', 'update-unit' => $product->id,
            'deactivate-warehouse' => $warehouse->id,
            'archive-supplier' => $supplier->id,
            'remove-assignment', 'deactivate-user' => $poster->id,
        };

        $mutationBlockedByPosting = in_array($mutation, ['archive-product', 'deactivate-warehouse', 'update-unit'], true);

        if ($postFirst) {
            $arguments = [$mutation, (string) $admin->id, (string) $resourceId];
            if ($mutation === 'remove-assignment') {
                $arguments[] = (string) $warehouse->id;
            }
            $worker = WorkerProcess::create('stock-operation.php', $arguments, timeout: 30);

            $result = $this->race(
                fn () => app(PostReceipt::class)->handle($poster, $document, 1),
                $worker,
                expectedExit: $mutationBlockedByPosting ? 2 : 0,
            );

            if ($mutationBlockedByPosting) {
                $this->assertSame('rejected', $result['status']);
                $this->assertSame('validation', $result['reason']);
                $this->assertContains(match ($mutation) {
                    'archive-product' => 'product',
                    'deactivate-warehouse' => 'warehouse',
                    'update-unit' => 'unit',
                }, $result['fields']);
            } else {
                $this->assertSame('success', $result['status']);
            }

            $this->assertSame(StockDocumentStatus::Posted, $document->refresh()->status);
            $this->assertSame(2, $document->lock_version);
            $this->assertStock('1.125', 1);
        } else {
            $worker = WorkerProcess::create('stock-operation.php', ['post', (string) $poster->id, (string) $document->id, '1'], timeout: 30);
            $result = $this->race($mutate, $worker, expectedExit: 2);
            $this->assertSame('rejected', $result['status']);

            if (in_array($mutation, ['remove-assignment', 'deactivate-user'], true)) {
                $this->assertSame('authorization', $result['reason']);
            } else {
                $this->assertSame('validation', $result['reason']);
                $this->assertContains(match ($mutation) {
                    'archive-product' => 'lines.0.product_id',
                    'deactivate-warehouse' => 'warehouse_id',
                    'archive-supplier' => 'supplier_id',
                    'update-unit' => 'lines.0.unit',
                }, $result['fields']);
            }

            $this->assertSame(StockDocumentStatus::Draft, $document->refresh()->status);
            $this->assertSame(1, $document->lock_version);
            $this->assertNull($document->posted_at);
            $this->assertNull($document->posted_by);
            $this->assertNull($document->lines()->sole()->product_name_snapshot);
            $this->assertDatabaseCount('inventory_balances', 0);
            $this->assertDatabaseCount('stock_movements', 0);
        }

        $mutationCommitted = ! $postFirst || ! $mutationBlockedByPosting;

        match ($mutation) {
            'archive-product' => $this->assertSame(! $mutationCommitted, $product->refresh()->is_active),
            'deactivate-warehouse' => $this->assertSame(! $mutationCommitted, $warehouse->refresh()->is_active),
            'archive-supplier' => $this->assertSame(! $mutationCommitted, $supplier->refresh()->is_active),
            'update-unit' => $this->assertSame($mutationCommitted ? UnitOfMeasurement::Piece : UnitOfMeasurement::Kilogram, $product->refresh()->unit),
            'remove-assignment' => $this->assertSame(! $mutationCommitted, $poster->warehouses()->whereKey($warehouse->id)->exists()),
            'deactivate-user' => $this->assertSame(! $mutationCommitted, $poster->refresh()->is_active),
        };
    }

    private function draft(Product $product, Warehouse $warehouse, string $quantity): StockDocument
    {
        $document = StockDocument::factory()->create(['warehouse_id' => $warehouse->id]);
        StockDocumentLine::factory()->create([
            'stock_document_id' => $document->id,
            'product_id' => $product->id,
            'unit' => $product->unit,
            'quantity' => $quantity,
        ]);

        return $document;
    }

    /**
     * Execute the first real use case in an outer transaction. Its advisory
     * lock remains held after the nested action returns. The independently
     * bootstrapped worker must be observed waiting on that same lock before
     * committing the parent transaction.
     */
    private function race(callable $first, Process $worker, int $expectedExit): array
    {
        $this->assertSame(0, DB::transactionLevel());
        $parentPid = (int) DB::scalar('SELECT pg_backend_pid()', useReadPdo: false);

        try {
            DB::beginTransaction();
            $first();
            $this->assertSame(1, DB::transactionLevel());

            $worker->start();
            $workerPid = AdvisoryLockBarrier::waitForBlockedWorker($worker, $parentPid, 1001);
            $this->assertNotSame($parentPid, $workerPid);
            DB::commit();

            $this->assertSame($expectedExit, $worker->wait(), $worker->getErrorOutput().' '.$worker->getOutput());
            $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($result);
            $this->assertSame(0, DB::transactionLevel());

            return $result;
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            if ($worker->isRunning()) {
                $worker->stop(0);
            }
        }
    }

    private function assertStock(string $expected, int $movements): void
    {
        $this->assertDatabaseCount('inventory_balances', 1);
        $this->assertDatabaseCount('stock_movements', $movements);
        $this->assertSame($expected, InventoryBalance::query()->sole()->quantity);
        $this->assertSame($expected, DB::table('stock_movements')->selectRaw('CAST(SUM(quantity_delta) AS TEXT) AS total')->value('total'));
    }
}
