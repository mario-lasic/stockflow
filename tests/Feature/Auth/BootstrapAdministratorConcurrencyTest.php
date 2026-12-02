<?php

namespace Tests\Feature\Auth;

use App\Actions\Auth\BootstrapAdministrator;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;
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
        $process = new Process(
            [
                PHP_BINARY,
                base_path('tests/Support/Workers/bootstrap-administrator.php'),
            ],
            base_path(),
            [
                'APP_ENV' => 'testing',
            ],
        );

        $process->setTimeout(10);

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

        $createProcess = static function (string $email): Process {
            $process = new Process(
                [
                    PHP_BINARY,
                    base_path('tests/Support/Workers/bootstrap-administrator.php'),
                    'bootstrap',
                    $email,
                ],
                base_path(),
                [
                    'APP_ENV' => 'testing',
                ],
            );

            $process->setTimeout(10);

            return $process;
        };

        $firstProcess = $createProcess($firstEmail);
        $secondProcess = $createProcess($secondEmail);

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

        $parentPid = DB::scalar('SELECT pg_backend_pid()');

        $secondProcess = new Process(
            [
                PHP_BINARY,
                base_path('tests/Support/Workers/bootstrap-administrator.php'),
                'bootstrap',
                $secondEmail,
            ],
            base_path(),
            [
                'APP_ENV' => 'testing',
            ],
        );

        $secondProcess->setTimeout(20);

        User::created(function (User $user) use (
            $secondProcess,
            $parentPid,
        ): void {
            $secondProcess->start();

            $this->waitForBootstrapLock($secondProcess, $parentPid);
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

    private function waitForBootstrapLock(
        Process $process,
        int $parentPid,
    ): void {
        $deadline = hrtime(true) + 10_000_000_000;

        while (hrtime(true) < $deadline) {
            if (! $process->isRunning()) {
                $this->fail(
                    'Worker terminated before waiting for the bootstrap lock.'
                );
            }

            if (preg_match(
                '/^BOOTSTRAP_BACKEND_PID=(\d+)\r?$/m',
                $process->getErrorOutput(),
                $matches,
            ) === 1) {
                $workerPid = (int) $matches[1];

                $waiting = DB::scalar(
                    "SELECT EXISTS (
                    SELECT 1
                    FROM pg_locks
                    WHERE pid = ?
                      AND locktype = 'advisory'
                      AND classid = 0
                      AND objid = 1001
                      AND objsubid = 1
                      AND NOT granted
                      AND CAST(? AS integer) = ANY(pg_blocking_pids(pid))
                )",
                    [$workerPid, $parentPid],
                    useReadPdo: false,
                );

                if ($waiting === true) {
                    return;
                }
            }

            usleep(50_000);
        }

        $this->fail('Worker did not wait for the bootstrap lock.');
    }
}
