<?php

namespace Tests\Feature\Products;

use App\Models\Category;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\Concurrency\WorkerProcess;
use Tests\TestCase;

class ProductSkuConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public static function firstTransactionOutcomes(): array
    {
        return [
            'first insert commits' => [true],
            'first insert rolls back' => [false],
        ];
    }

    #[DataProvider('firstTransactionOutcomes')]
    public function test_concurrent_inserts_enforce_global_sku_uniqueness(bool $commitFirst): void
    {
        $firstCategory = Category::factory()->create(['name' => 'First category']);
        $secondCategory = Category::factory()->create(['name' => 'Second category']);
        $sku = 'CONCURRENT-001';
        $parentPid = (int) DB::scalar('SELECT pg_backend_pid()', useReadPdo: false);
        $worker = WorkerProcess::create('insert-product.php', [(string) $secondCategory->id, $sku], timeout: 30);

        $this->assertSame(0, DB::transactionLevel());

        try {
            DB::beginTransaction();

            $firstId = DB::table('products')->insertGetId([
                'category_id' => $firstCategory->id,
                'sku' => $sku,
                'name' => 'First product',
                'unit' => 'pcs',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $worker->start();
            $workerPid = $this->waitForBlockedInsert($worker, $parentPid);
            $this->assertNotSame($parentPid, $workerPid);

            if ($commitFirst) {
                DB::commit();
            } else {
                DB::rollBack();
            }

            $this->assertSame($commitFirst ? 2 : 0, $worker->wait(), $worker->getErrorOutput());
            $outcome = json_decode($worker->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($outcome);
            $this->assertSame(0, DB::transactionLevel());
            $this->assertDatabaseCount('products', 1);

            if ($commitFirst) {
                $this->assertSame(['status' => 'duplicate', 'sqlstate' => '23505'], $outcome);
                $this->assertDatabaseHas('products', [
                    'id' => $firstId,
                    'sku' => $sku,
                    'category_id' => $firstCategory->id,
                    'name' => 'First product',
                ]);
            } else {
                $this->assertSame('inserted', $outcome['status']);
                $this->assertDatabaseMissing('products', ['id' => $firstId]);
                $this->assertDatabaseHas('products', [
                    'id' => $outcome['id'],
                    'sku' => $sku,
                    'category_id' => $secondCategory->id,
                    'name' => 'Worker product',
                ]);
            }
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            if ($worker->isRunning()) {
                $worker->stop(0);
            }
        }
    }

    private function waitForBlockedInsert(Process $worker, int $parentPid): int
    {
        $deadline = hrtime(true) + 10_000_000_000;

        while (hrtime(true) < $deadline) {
            if (! $worker->isRunning()) {
                $this->fail('Worker exited before waiting for the unique key. '.$worker->getErrorOutput());
            }

            $worker->checkTimeout();

            if (preg_match('/^WORKER_BACKEND_PID=(\d+)\r?$/m', $worker->getErrorOutput(), $matches) === 1) {
                $workerPid = (int) $matches[1];
                $blocked = DB::scalar(
                    <<<'SQL'
                    SELECT EXISTS (
                        SELECT 1
                        FROM pg_locks
                        WHERE pid = ?
                          AND locktype = 'transactionid'
                          AND NOT granted
                          AND CAST(? AS integer) = ANY(pg_blocking_pids(pid))
                    )
                    SQL,
                    [$workerPid, $parentPid],
                    useReadPdo: false,
                );

                if ($blocked === true) {
                    return $workerPid;
                }
            }

            usleep(50_000);
        }

        $this->fail('Worker did not wait for the first insert transaction.');
    }
}
