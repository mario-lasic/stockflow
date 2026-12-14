<?php

namespace Tests\Feature\Users;

use App\Actions\Users\ChangeUserRole;
use App\Actions\Users\DeactivateUser;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Concurrency\AdvisoryLockBarrier;
use Tests\Support\Concurrency\WorkerProcess;
use Tests\TestCase;

class AdministratorContinuityConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public static function operationOrders(): array
    {
        return [
            'deactivation commits before demotion' => ['deactivate', 'demote'],
            'demotion commits before deactivation' => ['demote', 'deactivate'],
        ];
    }

    #[DataProvider('operationOrders')]
    public function test_concurrent_self_changes_preserve_the_last_eligible_administrator(
        string $firstOperation,
        string $secondOperation,
    ): void {
        $script = 'administrator-continuity.php';
        $this->assertFileExists(base_path('tests/Support/Workers/'.$script));

        $first = User::factory()->create(['role' => UserRole::Admin]);
        $second = User::factory()->create(['role' => UserRole::Admin]);

        $this->assertSame(0, DB::transactionLevel());
        $parentPid = (int) DB::scalar('SELECT pg_backend_pid()', useReadPdo: false);
        $worker = WorkerProcess::create($script, [$secondOperation, (string) $second->id]);

        config(['database.connections.continuity_observer' => DB::connection()->getConfig()]);

        try {
            $observer = DB::connection('continuity_observer');
            $observerPid = (int) $observer->scalar('SELECT pg_backend_pid()', useReadPdo: false);
            $this->assertNotSame($parentPid, $observerPid);
            $this->assertSame('stockflow_test', $observer->scalar('SELECT current_database()'));
            $this->assertSame('stockflow_test', $observer->scalar('SELECT current_user'));

            $admins = User::on('continuity_observer')->eligibleAdministrators();
            $this->assertSame(2, $admins->count());
            $before = $observer->table('users')->find($second->id);
            $this->assertNotNull($before);

            // The first update has executed, but its transaction still holds the lock.
            User::updated(function (User $user) use ($first, $worker, $parentPid, $observerPid): void {
                $this->assertTrue($user->is($first));
                $this->assertGreaterThan(0, DB::transactionLevel());
                $worker->start();
                $workerPid = AdvisoryLockBarrier::waitForBlockedWorker($worker, $parentPid, 1001);
                $this->assertNotSame($parentPid, $workerPid);
                $this->assertNotSame($observerPid, $workerPid);
            });

            if ($firstOperation === 'deactivate') {
                (new DeactivateUser)->handle($first, $first);
            } else {
                (new ChangeUserRole)->handle($first, $first, UserRole::Operator);
            }

            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame(2, $worker->wait(), $worker->getErrorOutput());
            $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($result);
            $this->assertSame('rejected', $result['status']);
            $this->assertSame('last_eligible_administrator', $result['reason']);
            $this->assertSame($secondOperation, $result['operation']);
            $this->assertSame($second->id, $result['user_id']);

            $committed = User::on('continuity_observer')->findOrFail($first->id);
            $this->assertSame($firstOperation === 'demote', $committed->is_active);
            $this->assertSame(
                $firstOperation === 'demote' ? UserRole::Operator : UserRole::Admin,
                $committed->role,
            );
            $this->assertSame([$second->id], $admins->pluck('id')->all());
            $this->assertEquals($before, $observer->table('users')->find($second->id));
        } finally {
            if ($worker->isRunning()) {
                $worker->stop(0);
            }

            DB::purge('continuity_observer');
        }
    }
}
