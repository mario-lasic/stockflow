<?php

namespace Tests\Feature\Issues;

use App\Actions\Issues\PostIssue;
use App\Actions\Receipts\PostReceipt;
use App\Actions\Warehouses\RemoveWarehouseAssignment;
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
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\Concurrency\AdvisoryLockBarrier;
use Tests\Support\Concurrency\WorkerProcess;
use Tests\TestCase;

class IssuePostingConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_two_issues_cannot_spend_the_same_available_quantity(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $this->receive($actor, $product, $warehouse, '5.000');
        $first = $this->draft(StockDocumentType::Issue, $product, $warehouse, '4.000');
        $second = $this->draft(StockDocumentType::Issue, $product, $warehouse, '4.000');
        $worker = $this->issueWorker($actor, $second);

        $result = $this->race(fn () => app(PostIssue::class)->handle($actor, $first, 1), $worker, expectedExit: 2);

        $this->assertSame('rejected', $result['status']);
        $this->assertSame('validation', $result['reason']);
        $this->assertContains('lines.0.quantity', $result['fields']);
        $this->assertSame(StockDocumentStatus::Posted, $first->refresh()->status);
        $this->assertSame(2, $first->lock_version);
        $this->assertDraft($second);
        $this->assertStock('1.000', 2);
        $this->assertSame('-4.000', StockMovement::query()->where('type', StockMovementType::Issue)->sole()->quantity_delta);
    }

    public function test_two_submissions_of_the_same_draft_decrement_stock_once(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $this->receive($actor, $product, $warehouse, '5.000');
        $issue = $this->draft(StockDocumentType::Issue, $product, $warehouse, '2.000');

        $result = $this->race(
            fn () => app(PostIssue::class)->handle($actor, $issue, 1),
            $this->issueWorker($actor, $issue),
            expectedExit: 2,
        );

        $this->assertSame('rejected', $result['status']);
        $this->assertSame('validation', $result['reason']);
        $this->assertContains('document', $result['fields']);
        $this->assertSame(StockDocumentStatus::Posted, $issue->refresh()->status);
        $this->assertSame(2, $issue->lock_version);
        $this->assertStock('3.000', 2);
    }

    public function test_issue_waits_for_first_receipt_and_spends_only_committed_stock(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $receipt = $this->draft(StockDocumentType::Receipt, $product, $warehouse, '4.125');
        $issue = $this->draft(StockDocumentType::Issue, $product, $warehouse, '1.125');

        $this->assertDatabaseCount('inventory_balances', 0);
        $result = $this->race(
            fn () => app(PostReceipt::class)->handle($actor, $receipt, 1),
            $this->issueWorker($actor, $issue),
            expectedExit: 0,
        );

        $this->assertSame('success', $result['status']);
        $this->assertSame(StockDocumentStatus::Posted, $receipt->refresh()->status);
        $this->assertSame(StockDocumentStatus::Posted, $issue->refresh()->status);
        $this->assertStock('3.000', 2);
    }

    public function test_receipt_waits_for_issue_and_retains_both_stock_changes(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $this->receive($actor, $product, $warehouse, '5.125');
        $issue = $this->draft(StockDocumentType::Issue, $product, $warehouse, '2.125');
        $receipt = $this->draft(StockDocumentType::Receipt, $product, $warehouse, '1.125');
        $worker = WorkerProcess::create('stock-operation.php', ['post', (string) $actor->id, (string) $receipt->id, '1'], timeout: 30);

        $result = $this->race(fn () => app(PostIssue::class)->handle($actor, $issue, 1), $worker, expectedExit: 0);

        $this->assertSame('success', $result['status']);
        $this->assertSame(StockDocumentStatus::Posted, $issue->refresh()->status);
        $this->assertSame(StockDocumentStatus::Posted, $receipt->refresh()->status);
        $this->assertStock('4.125', 3);
    }

    public static function accessCommitOrders(): array
    {
        return [
            'assignment removal first' => [false],
            'issue posting first' => [true],
        ];
    }

    #[DataProvider('accessCommitOrders')]
    public function test_assignment_removal_and_issue_posting_follow_commit_order(bool $postFirst): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $operator = User::factory()->create(['role' => UserRole::Operator]);
        $warehouse = Warehouse::factory()->create();
        $operator->warehouses()->attach($warehouse->id);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $this->receive($admin, $product, $warehouse, '5.000');
        $issue = $this->draft(StockDocumentType::Issue, $product, $warehouse, '4.000');

        if ($postFirst) {
            $worker = WorkerProcess::create('stock-operation.php', [
                'remove-assignment', (string) $admin->id, (string) $operator->id, (string) $warehouse->id,
            ], timeout: 30);
            $result = $this->race(fn () => app(PostIssue::class)->handle($operator, $issue, 1), $worker, expectedExit: 0);

            $this->assertSame('success', $result['status']);
            $this->assertSame(StockDocumentStatus::Posted, $issue->refresh()->status);
            $this->assertStock('1.000', 2);
        } else {
            $result = $this->race(
                fn () => app(RemoveWarehouseAssignment::class)->handle($admin, $operator, $warehouse),
                $this->issueWorker($operator, $issue),
                expectedExit: 2,
            );

            $this->assertSame('rejected', $result['status']);
            $this->assertSame('authorization', $result['reason']);
            $this->assertDraft($issue);
            $this->assertStock('5.000', 1);
        }

        $this->assertFalse($operator->warehouses()->whereKey($warehouse->id)->exists());
    }

    private function issueWorker(User $actor, StockDocument $issue): Process
    {
        return WorkerProcess::create('stock-operation.php', ['post-issue', (string) $actor->id, (string) $issue->id, '1'], timeout: 30);
    }

    private function receive(User $actor, Product $product, Warehouse $warehouse, string $quantity): void
    {
        $receipt = $this->draft(StockDocumentType::Receipt, $product, $warehouse, $quantity);
        app(PostReceipt::class)->handle($actor, $receipt, 1);
    }

    private function draft(StockDocumentType $type, Product $product, Warehouse $warehouse, string $quantity): StockDocument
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

    private function assertDraft(StockDocument $document): void
    {
        $document->refresh();
        $this->assertSame(StockDocumentStatus::Draft, $document->status);
        $this->assertSame(1, $document->lock_version);
        $this->assertNull($document->posted_by);
        $this->assertNull($document->posted_at);
        $this->assertNull($document->warehouse_name_snapshot);
        $this->assertNull($document->lines()->sole()->product_name_snapshot);
        $this->assertDatabaseMissing('stock_movements', ['stock_document_id' => $document->id]);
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
