<?php

namespace Tests\Feature\Documents;

use App\Actions\Documents\ReverseStockDocument;
use App\Actions\Issues\PostIssue;
use App\Actions\Products\ArchiveProduct;
use App\Actions\Receipts\PostReceipt;
use App\Actions\Warehouses\RemoveWarehouseAssignment;
use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Enums\UnitOfMeasurement;
use App\Enums\UserRole;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\Concurrency\AdvisoryLockBarrier;
use Tests\Support\Concurrency\WorkerProcess;
use Tests\TestCase;

class ReversalConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function tearDown(): void
    {
        try {
            // The production migration intentionally refuses to discard reversal
            // history. Clean only this isolated test database before rollback.
            if (Schema::hasTable('stock_document_reversals')) {
                DB::table('stock_movements')->where('type', 'reversal')->delete();
                DB::table('stock_document_reversals')->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_duplicate_reversal_commits_only_one_compensation(): void
    {
        [$actor, $warehouse, $product] = $this->fixture();
        $receipt = $this->draft(StockDocumentType::Receipt, $warehouse, $product, '8.000');
        app(PostReceipt::class)->handle($actor, $receipt, 1);

        $result = $this->race(
            fn () => app(ReverseStockDocument::class)->handle($actor, $receipt, 2, 'First correction'),
            $this->worker('reverse-document', $actor, $receipt, 2),
            2,
        );

        $this->assertSame('validation', $result['reason']);
        $this->assertContains('document', $result['fields']);
        $this->assertSame(StockDocumentStatus::Reversed, $receipt->refresh()->status);
        $this->assertSame(3, $receipt->lock_version);
        $this->assertDatabaseCount('stock_document_reversals', 1);
        $this->assertStock('0.000', 2);
    }

    public static function issueAndReversalOrders(): array
    {
        return [
            'issue commits first' => [true],
            'receipt reversal commits first' => [false],
        ];
    }

    #[DataProvider('issueAndReversalOrders')]
    public function test_issue_and_receipt_reversal_cannot_spend_the_same_stock(bool $issueFirst): void
    {
        [$actor, $warehouse, $product] = $this->fixture();
        $receipt = $this->draft(StockDocumentType::Receipt, $warehouse, $product, '8.000');
        app(PostReceipt::class)->handle($actor, $receipt, 1);
        $issue = $this->draft(StockDocumentType::Issue, $warehouse, $product, '6.000');

        if ($issueFirst) {
            $result = $this->race(
                fn () => app(PostIssue::class)->handle($actor, $issue, 1),
                $this->worker('reverse-document', $actor, $receipt, 2),
                2,
            );
            $this->assertSame(StockDocumentStatus::Posted, $receipt->refresh()->status);
            $this->assertSame(StockDocumentStatus::Posted, $issue->refresh()->status);
            $this->assertDatabaseCount('stock_document_reversals', 0);
            $this->assertStock('2.000', 2);
        } else {
            $result = $this->race(
                fn () => app(ReverseStockDocument::class)->handle($actor, $receipt, 2, 'Correction'),
                $this->worker('post-issue', $actor, $issue, 1),
                2,
            );
            $this->assertSame(StockDocumentStatus::Reversed, $receipt->refresh()->status);
            $this->assertSame(StockDocumentStatus::Draft, $issue->refresh()->status);
            $this->assertDatabaseCount('stock_document_reversals', 1);
            $this->assertStock('0.000', 2);
        }

        $this->assertSame('validation', $result['reason']);
        $this->assertContains('lines.0.quantity', $result['fields']);
    }

    public function test_posting_a_document_invalidates_a_stale_reversal_review(): void
    {
        [$actor, $warehouse, $product] = $this->fixture();
        $receipt = $this->draft(StockDocumentType::Receipt, $warehouse, $product, '8.000');

        $result = $this->race(
            fn () => app(PostReceipt::class)->handle($actor, $receipt, 1),
            $this->worker('reverse-document', $actor, $receipt, 1),
            2,
        );

        $this->assertSame('validation', $result['reason']);
        $this->assertContains('lock_version', $result['fields']);
        $this->assertSame(StockDocumentStatus::Posted, $receipt->refresh()->status);
        $this->assertDatabaseCount('stock_document_reversals', 0);
        $this->assertStock('8.000', 1);
    }

    public static function assignmentOrders(): array
    {
        return [
            'revocation commits first' => [false],
            'reversal commits first' => [true],
        ];
    }

    #[DataProvider('assignmentOrders')]
    public function test_reversal_and_assignment_revocation_follow_committed_order(bool $reverseFirst): void
    {
        [$admin, $warehouse, $product] = $this->fixture();
        $manager = User::factory()->create(['role' => UserRole::Manager]);
        $manager->warehouses()->attach($warehouse->id);
        $receipt = $this->draft(StockDocumentType::Receipt, $warehouse, $product, '8.000');
        app(PostReceipt::class)->handle($admin, $receipt, 1);

        if ($reverseFirst) {
            $result = $this->race(
                fn () => app(ReverseStockDocument::class)->handle($manager, $receipt, 2, 'Correction'),
                WorkerProcess::create('stock-operation.php', ['remove-assignment', (string) $admin->id, (string) $manager->id, (string) $warehouse->id], timeout: 30),
                0,
            );

            $this->assertSame('success', $result['status']);
            $this->assertSame(StockDocumentStatus::Reversed, $receipt->refresh()->status);
            $this->assertDatabaseCount('stock_document_reversals', 1);
            $this->assertStock('0.000', 2);
        } else {
            $result = $this->race(
                fn () => app(RemoveWarehouseAssignment::class)->handle($admin, $manager, $warehouse),
                $this->worker('reverse-document', $manager, $receipt, 2),
                2,
            );

            $this->assertSame('authorization', $result['reason']);
            $this->assertSame(StockDocumentStatus::Posted, $receipt->refresh()->status);
            $this->assertDatabaseCount('stock_document_reversals', 0);
            $this->assertStock('8.000', 1);
        }

        $this->assertFalse($manager->warehouses()->whereKey($warehouse->id)->exists());
    }

    public static function archiveOrders(): array
    {
        return [
            'archive commits first' => [false],
            'issue reversal commits first' => [true],
        ];
    }

    #[DataProvider('archiveOrders')]
    public function test_archive_and_issue_reversal_preserve_the_zero_stock_retirement_rule(bool $reverseFirst): void
    {
        [$actor, $warehouse, $product] = $this->fixture();
        $receipt = $this->draft(StockDocumentType::Receipt, $warehouse, $product, '8.000');
        app(PostReceipt::class)->handle($actor, $receipt, 1);
        $issue = $this->draft(StockDocumentType::Issue, $warehouse, $product, '8.000');
        app(PostIssue::class)->handle($actor, $issue, 1);

        if ($reverseFirst) {
            $result = $this->race(
                fn () => app(ReverseStockDocument::class)->handle($actor, $issue, 2, 'Correction'),
                WorkerProcess::create('stock-operation.php', ['archive-product', (string) $actor->id, (string) $product->id], timeout: 30),
                2,
            );

            $this->assertSame('validation', $result['reason']);
            $this->assertTrue($product->refresh()->is_active);
            $this->assertSame(StockDocumentStatus::Reversed, $issue->refresh()->status);
            $this->assertStock('8.000', 3);
            $this->assertDatabaseCount('stock_document_reversals', 1);
        } else {
            $result = $this->race(
                fn () => app(ArchiveProduct::class)->handle($actor, $product),
                $this->worker('reverse-document', $actor, $issue, 2),
                2,
            );

            $this->assertSame('validation', $result['reason']);
            $this->assertContains('lines.0.product_id', $result['fields']);
            $this->assertFalse($product->refresh()->is_active);
            $this->assertSame(StockDocumentStatus::Posted, $issue->refresh()->status);
            $this->assertStock('0.000', 2);
            $this->assertDatabaseCount('stock_document_reversals', 0);
        }
    }

    /** @return array{User, Warehouse, Product} */
    private function fixture(): array
    {
        return [
            User::factory()->create(['role' => UserRole::Admin]),
            Warehouse::factory()->create(),
            Product::factory()->create(['unit' => UnitOfMeasurement::Piece]),
        ];
    }

    private function draft(StockDocumentType $type, Warehouse $warehouse, Product $product, string $quantity): StockDocument
    {
        $document = StockDocument::factory()->create(['type' => $type, 'warehouse_id' => $warehouse->id]);
        StockDocumentLine::factory()->create([
            'stock_document_id' => $document->id,
            'product_id' => $product->id,
            'unit' => $product->unit,
            'quantity' => $quantity,
        ]);

        return $document;
    }

    private function worker(string $operation, User $actor, StockDocument $document, int $version): Process
    {
        return WorkerProcess::create('stock-operation.php', [$operation, (string) $actor->id, (string) $document->id, (string) $version], timeout: 30);
    }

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
