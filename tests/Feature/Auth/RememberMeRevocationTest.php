<?php

namespace Tests\Feature\Auth;

use App\Actions\Users\DeactivateUser;
use App\Actions\Users\ReactivateUser;
use App\Enums\UserRole;
use App\Exceptions\Users\LastEligibleAdministratorException;
use App\Models\User;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RememberMeRevocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_deactivation_revokes_remember_token_and_reactivation_does_not_restore_it(): void
    {
        $administrator = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $user = User::factory()->create([
            'session_version' => 7,
            'remember_token' => 'original-remember-token',
        ]);

        $deactivate = new DeactivateUser;
        $reactivate = new ReactivateUser;

        $deactivate->handle($administrator, $user);

        $user->refresh();

        $this->assertFalse($user->is_active);
        $this->assertSame(8, $user->session_version);
        $this->assertNull($user->remember_token);

        $deactivate->handle($administrator, $user);

        $user->refresh();

        $this->assertSame(8, $user->session_version);
        $this->assertNull($user->remember_token);

        $reactivate->handle($administrator, $user);

        $user->refresh();

        $this->assertTrue($user->is_active);
        $this->assertSame(8, $user->session_version);
        $this->assertNull($user->remember_token);
    }

    public function test_rejected_deactivation_preserves_remember_token(): void
    {
        $administrator = User::factory()->create([
            'role' => UserRole::Admin,
            'session_version' => 7,
            'remember_token' => 'original-remember-token',
        ]);

        $action = new DeactivateUser;

        try {
            $action->handle(
                $administrator,
                $administrator,
            );

            $this->fail(
                'LastEligibleAdministratorException expected.',
            );
        } catch (LastEligibleAdministratorException) {
            // Expected exception.
        }

        $administrator->refresh();

        $this->assertTrue($administrator->is_active);
        $this->assertSame(7, $administrator->session_version);
        $this->assertSame(
            'original-remember-token',
            $administrator->remember_token,
        );
    }

    public function test_remember_token_revocation_is_rolled_back_with_deactivation(): void
    {
        $administrator = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $user = User::factory()->create([
            'session_version' => 7,
            'remember_token' => 'original-remember-token',
        ]);

        $failure = new RuntimeException(
            'Simulated deactivation failure.',
        );

        User::updated(function (User $updatedUser) use (
            $user,
            $failure,
        ): void {
            if (! $updatedUser->is($user)) {
                return;
            }

            $this->assertDatabaseHas('users', [
                'id' => $user->id,
                'is_active' => false,
                'session_version' => 8,
                'remember_token' => null,
            ]);

            throw $failure;
        });

        $action = new DeactivateUser;

        try {
            $action->handle($administrator, $user);

            $this->fail('RuntimeException expected.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $user->refresh();

        $this->assertTrue($user->is_active);
        $this->assertSame(7, $user->session_version);
        $this->assertSame(
            'original-remember-token',
            $user->remember_token,
        );
    }

    public function test_valid_remember_cookie_can_restore_authentication(): void
    {
        $user = User::factory()->create([
            'session_version' => 7,
        ]);

        [$cookieName, $cookieValue] = $this->rememberedLogin($user);

        $this->discardCurrentSession();

        $this->withUnencryptedCookie(
            $cookieName,
            $cookieValue,
        )
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSessionHas('auth.session_version', 7);

        $this->assertAuthenticatedAs($user);
    }

    #[DataProvider('revokedAccountStateProvider')]
    public function test_revoked_remember_cookie_cannot_restore_authentication(
        bool $reactivate,
    ): void {
        $administrator = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $user = User::factory()->create([
            'session_version' => 7,
        ]);

        [$cookieName, $cookieValue] = $this->rememberedLogin($user);

        $this->discardCurrentSession();

        $deactivate = new DeactivateUser;
        $deactivate->handle($administrator, $user);

        if ($reactivate) {
            $action = new ReactivateUser;
            $action->handle($administrator, $user);
        }

        $this->withUnencryptedCookie(
            $cookieName,
            $cookieValue,
        )
            ->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionMissing('auth.session_version');

        $this->assertGuest();
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function revokedAccountStateProvider(): array
    {
        return [
            'deactivated account' => [false],
            'reactivated account' => [true],
        ];
    }

    /**
     * @return array{string, string}
     */
    private function rememberedLogin(User $user): array
    {
        $cookieName = Auth::guard('web')->getRecallerName();

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
            'remember' => true,
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertCookie($cookieName);

        $this->assertAuthenticatedAs($user);

        $cookie = $response->getCookie(
            $cookieName,
            decrypt: false,
        );

        $this->assertNotNull($cookie);

        return [$cookieName, $cookie->getValue()];
    }

    private function discardCurrentSession(): void
    {
        session()->invalidate();
        session()->regenerateToken();

        Auth::forgetGuards();
    }

    #[DataProvider('authenticationRememberProvider')]
    public function test_authentication_holds_administrator_continuity_lock(
        bool $remember,
    ): void {
        $user = User::factory()->create([
            'is_active' => true,
            'session_version' => 7,
            'remember_token' => null,
        ]);

        $lockStates = [];

        $this->assertFalse(
            $this->holdsAdministratorContinuityLock(),
        );

        Event::listen(
            Attempting::class,
            function (Attempting $event) use (&$lockStates): void {
                if ($event->guard === 'web') {
                    $lockStates['attempting'] =
                        $this->holdsAdministratorContinuityLock();
                }
            },
        );

        Event::listen(
            Login::class,
            function (Login $event) use (&$lockStates): void {
                if ($event->guard === 'web') {
                    $lockStates['login'] =
                        $this->holdsAdministratorContinuityLock();
                }
            },
        );

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
            'remember' => $remember,
        ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('auth.session_version', 7);

        $this->assertAuthenticatedAs($user);

        $this->assertSame([
            'attempting' => true,
            'login' => true,
        ], $lockStates);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function authenticationRememberProvider(): array
    {
        return [
            'standard authentication' => [false],
            'remembered authentication' => [true],
        ];
    }

    private function holdsAdministratorContinuityLock(): bool
    {
        return (int) DB::scalar(
            <<<'SQL'
        SELECT COUNT(*)
        FROM pg_locks
        WHERE locktype = 'advisory'
            AND pid = pg_backend_pid()
            AND classid = 0
            AND objid = 1001
            AND objsubid = 1
            AND granted = true
        SQL
        ) > 0;
    }
}
