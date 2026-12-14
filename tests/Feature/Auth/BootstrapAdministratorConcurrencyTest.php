<?php

namespace Tests\Feature\Auth;

use App\Actions\Auth\BootstrapAdministrator;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;
use Tests\Support\Concurrency\AdvisoryLockBarrier;
use Tests\Support\Concurrency\WorkerProcess;
use Tests\TestCase;

class BootstrapAdministratorConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_bootstrap_commits_and_releases_advisory_lock(): void
    {
        $name = 'StockFlow Administrator';
        $email = 'admin@example.com';
        $password = 'SecureTestPassword123!';

        $action = new BootstrapAdministrator;

        config([
            'database.connections.bootstrap_observer' => DB::connection()
                ->getConfig(),
        ]);

        $observer = DB::connection('bootstrap_observer');

        try {
            $this->assertNotSame(
                DB::scalar('SELECT pg_backend_pid()'),
                $observer->scalar('SELECT pg_backend_pid()'),
            );

            $this->assertSame(
                'stockflow_test',
                $observer->scalar('SELECT current_database()'),
            );

            $this->assertSame(
                'stockflow_test',
                $observer->scalar('SELECT current_user'),
            );

            $this->assertSame(0, DB::transactionLevel());
            $user = $action->handle($name, $email, $password);
            $this->assertSame(0, DB::transactionLevel());
            $this->assertTrue($observer->table('users')
                ->where('id', $user->id)
                ->exists());
            $observer->transaction(function () use ($observer) {
                $acquired = $observer->scalar('SELECT pg_try_advisory_xact_lock(1001) AS locked');
                $this->assertTrue($acquired);
            });
        } finally {
            DB::purge('bootstrap_observer');
        }
    }

    public function test_bootstrap_rolls_back_and_releases_advisory_lock_on_failure(): void
    {
        $name = 'StockFlow Administrator';
        $email = 'admin@example.com';
        $password = 'SecureTestPassword123!';

        $action = new BootstrapAdministrator;

        config([
            'database.connections.bootstrap_observer' => DB::connection()
                ->getConfig(),
        ]);

        $observer = DB::connection('bootstrap_observer');

        try {
            $this->assertNotSame(
                DB::scalar('SELECT pg_backend_pid()'),
                $observer->scalar('SELECT pg_backend_pid()'),
            );

            $this->assertSame(
                'stockflow_test',
                $observer->scalar('SELECT current_database()'),
            );

            $this->assertSame(
                'stockflow_test',
                $observer->scalar('SELECT current_user'),
            );

            $failure = new RuntimeException(
                'Simulated failure after administrator creation.'
            );

            User::created(function (User $user) use ($failure): void {
                throw $failure;
            });

            $this->assertSame(0, DB::transactionLevel());
            try {
                $action->handle($name, $email, $password);

                $this->fail('Expected RuntimeException was not thrown.');
            } catch (RuntimeException $e) {
                $this->assertSame($failure, $e);
            }
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame(0,
                $observer->table('users')
                    ->count('id'));
            $observer->transaction(function () use ($observer) {
                $acquired = $observer->scalar(
                    'SELECT pg_try_advisory_xact_lock(1001)'
                );

                $this->assertSame(true, $acquired);
            });
        } finally {
            DB::purge('bootstrap_observer');
        }
    }

    /**
     * @throws JsonException
     */
    public function test_worker_connects_to_testing_database(): void
    {
        $process = WorkerProcess::create(
            'bootstrap-administrator.php',
            timeout: 10,
        );

        $process->mustRun();
        $data = json_decode(
            $process->getOutput(),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertIsArray($data);
        $this->assertSame('testing', $data['environment']);
        $this->assertSame('stockflow_test', $data['database']);
        $this->assertSame('stockflow_test', $data['username']);
        $this->assertIsInt($data['backend_pid']);
        $this->assertNotSame(DB::scalar('SELECT pg_backend_pid()'), $data['backend_pid']);
    }

    public function test_worker_reports_bootstrap_outcomes(): void
    {
        $firstEmail = 'admin-a@example.com';
        $secondEmail = 'admin-b@example.com';

        $firstProcess = WorkerProcess::create(
            'bootstrap-administrator.php',
            ['bootstrap', $firstEmail],
            timeout: 10,
        );
        $secondProcess = WorkerProcess::create(
            'bootstrap-administrator.php',
            ['bootstrap', $secondEmail],
            timeout: 10,
        );

        $this->assertDatabaseCount('users', 0);
        $firstExitCode = $firstProcess->run();
        $this->assertSame(0, $firstExitCode);
        $firstData = json_decode($firstProcess->getOutput(),
            associative: true,
            flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($firstData);
        $this->assertIsInt($firstData['user_id']);
        $this->assertArrayHasKey('status', $firstData);
        $this->assertArrayHasKey('email', $firstData);
        $this->assertArrayHasKey('user_id', $firstData);
        $this->assertSame('success', $firstData['status']);
        $this->assertSame($firstEmail, $firstData['email']);

        $secondExitCode = $secondProcess->run();
        $this->assertSame(2, $secondExitCode);
        $secondData = json_decode($secondProcess->getOutput(),
            associative: true,
            flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($secondData);
        $this->assertSame(['status' => 'rejected', 'reason' => 'bootstrap_not_allowed'], $secondData);

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', [
            'email' => $firstEmail,
            'id' => $firstData['user_id'],
        ]);
    }

    public function test_concurrent_bootstrap_attempts_create_only_one_administrator(): void
    {
        $firstEmail = 'admin-a@example.com';
        $secondEmail = 'admin-b@example.com';

        $name = 'StockFlow Administrator';
        $password = 'SecureTestPassword123!';

        $action = new BootstrapAdministrator;

        $parentPid = (int) DB::scalar('SELECT pg_backend_pid()', useReadPdo: false);

        $secondProcess = WorkerProcess::create(
            'bootstrap-administrator.php',
            ['bootstrap', $secondEmail],
        );

        User::created(function (User $user) use (
            $secondProcess,
            $parentPid,
        ): void {
            $secondProcess->start();

            AdvisoryLockBarrier::waitForBlockedWorker(
                $secondProcess,
                blockingPid: $parentPid,
                lockKey: 1001,
            );
        });

        config([
            'database.connections.bootstrap_observer' => DB::connection()
                ->getConfig(),
        ]);

        $observer = DB::connection('bootstrap_observer');
        try {
            $this->assertNotSame(
                DB::scalar('SELECT pg_backend_pid()'),
                $observer->scalar('SELECT pg_backend_pid()'),
            );

            $this->assertSame(
                'stockflow_test',
                $observer->scalar('SELECT current_database()'),
            );

            $this->assertSame(
                'stockflow_test',
                $observer->scalar('SELECT current_user'),
            );
            $this->assertSame(0, DB::transactionLevel());
            $this->assertDatabaseCount('users', 0);
            $firstUser = $action->handle($name, $firstEmail, $password);
            $this->assertSame(0, DB::transactionLevel());
            $secondExitCode = $secondProcess->wait();
            $this->assertSame(2, $secondExitCode);
            $secondData = json_decode($secondProcess->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($secondData);
            $this->assertSame(['status' => 'rejected', 'reason' => 'bootstrap_not_allowed'], $secondData);
            $this->assertDatabaseCount('users', 1);
            $this->assertDatabaseHas('users', [
                'id' => $firstUser->id,
                'email' => $firstEmail,
            ]);
            $this->assertDatabaseMissing('users', [
                'email' => $secondEmail,
            ]);
            $this->assertSame(true, $observer->scalar('SELECT pg_try_advisory_xact_lock(1001)'));
        } finally {
            DB::purge('bootstrap_observer');
            if ($secondProcess->isRunning()) {
                $secondProcess->stop(0);
            }
        }
    }
}
