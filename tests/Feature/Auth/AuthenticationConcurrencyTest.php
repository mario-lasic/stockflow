<?php

namespace Tests\Feature\Auth;

use App\Actions\Users\DeactivateUser;
use App\Actions\Users\ReactivateUser;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\Concurrency\AdvisoryLockBarrier;
use Tests\Support\Concurrency\WorkerProcess;
use Tests\TestCase;

class AuthenticationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $administrator;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(0, DB::transactionLevel());
        $this->administrator = User::factory()->create(['role' => UserRole::Admin]);
        $this->user = User::factory()->create([
            'session_version' => 7,
            'remember_token' => null,
        ]);

        config(['database.connections.auth_observer' => DB::connection()->getConfig()]);
        $observer = DB::connection('auth_observer');
        $this->assertSame('stockflow_test', $observer->scalar('SELECT current_database()'));
        $this->assertSame('stockflow_test', $observer->scalar('SELECT current_user'));
        $this->assertSame(2, $observer->table('users')->count());
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('auth_observer');
        } finally {
            parent::tearDown();
        }
    }

    public static function loginModes(): array
    {
        return [
            'standard' => [false],
            'remembered' => [true],
        ];
    }

    #[DataProvider('loginModes')]
    public function test_deactivation_first_rejects_waiting_login(bool $remember): void
    {
        $arguments = [$this->user->email, $remember ? '1' : '0'];

        // Prove the same credentials and request work before the account changes.
        $control = WorkerProcess::create('authenticate.php', $arguments);
        $control->mustRun();
        $success = json_decode($control->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(200, $success['http_status']);
        $this->assertSame($this->user->id, $success['user_id']);
        $this->assertSame(7, $success['session_version']);
        $this->assertSame($remember, $success['remember_cookie']);

        $login = WorkerProcess::create('authenticate.php', $arguments);
        User::updated(function (User $updated) use ($login): void {
            $this->assertTrue($updated->is($this->user));
            $this->assertFalse($updated->is_active);
            $this->startContender($login);
        });

        try {
            (new DeactivateUser)->handle($this->administrator, $this->user);

            $this->assertSame(2, $login->wait(), $login->getErrorOutput());
            $failure = json_decode($login->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(422, $failure['http_status']);
            $this->assertTrue($failure['invalid_credentials']);
            $this->assertNull($failure['user_id']);
            $this->assertNull($failure['session_version']);
            $this->assertFalse($failure['remember_cookie']);
            $this->assertRevoked();
        } finally {
            if ($login->isRunning()) {
                $login->stop(0);
            }
        }
    }

    #[DataProvider('loginModes')]
    public function test_login_first_cannot_restore_access_after_deactivation(bool $remember): void
    {
        $deactivate = WorkerProcess::create('administrator-continuity.php', [
            'deactivate', (string) $this->administrator->id, (string) $this->user->id,
        ]);

        // The Login event fires before the authentication transaction commits.
        Event::listen(Login::class, function (Login $event) use ($deactivate): void {
            $this->assertSame('web', $event->guard);
            $this->assertTrue($this->user->is($event->user));
            $this->startContender($deactivate);
        });

        try {
            $cookieName = Auth::guard('web')->getRecallerName();
            $response = $this->withoutExceptionHandling()->post(route('login.store'), [
                'email' => $this->user->email,
                'password' => 'password',
                'remember' => $remember,
            ]);
            $this->withExceptionHandling();
            $response->assertSessionHasNoErrors()->assertSessionHas('auth.session_version', 7);
            $this->assertAuthenticatedAs($this->user);
            $cookie = $response->getCookie($cookieName, decrypt: false);
            $this->assertSame($remember, $cookie !== null);

            $this->assertSame(0, $deactivate->wait(), $deactivate->getErrorOutput());
            $result = json_decode($deactivate->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('success', $result['status']);
            $this->assertSame('deactivate', $result['operation']);
            $this->assertSame($this->user->id, $result['user_id']);
            $this->assertRevoked();

            // Reactivate before the next request so is_active alone cannot explain denial.
            (new ReactivateUser)->handle($this->administrator, $this->user);
            $this->assertTrue($this->user->refresh()->is_active);
            Auth::forgetGuards();
            $this->get(route('dashboard'))
                ->assertRedirect(route('login'))
                ->assertSessionMissing('auth.session_version');
            $this->assertGuest();

            if ($cookie !== null) {
                Auth::forgetGuards();
                $this->withUnencryptedCookie($cookieName, $cookie->getValue())
                    ->get(route('dashboard'))
                    ->assertRedirect(route('login'));
                $this->assertGuest();
            }
        } finally {
            if ($deactivate->isRunning()) {
                $deactivate->stop(0);
            }
        }
    }

    private function startContender(Process $worker): void
    {
        $this->assertGreaterThan(0, DB::transactionLevel());
        $parentPid = (int) DB::scalar('SELECT pg_backend_pid()', useReadPdo: false);
        $observerPid = (int) DB::connection('auth_observer')->scalar('SELECT pg_backend_pid()');
        $this->assertNotSame($parentPid, $observerPid);

        $worker->start();
        $workerPid = AdvisoryLockBarrier::waitForBlockedWorker($worker, $parentPid, 1001);
        $this->assertNotSame($parentPid, $workerPid);
        $this->assertNotSame($observerPid, $workerPid);
    }

    private function assertRevoked(): void
    {
        $this->assertSame(0, DB::transactionLevel());
        $user = User::on('auth_observer')->findOrFail($this->user->id);
        $this->assertFalse($user->is_active);
        $this->assertSame(8, $user->session_version, 'Deactivation must increment the session version.');
        $this->assertNull($user->remember_token, 'Deactivation must revoke the remember token.');
    }
}
