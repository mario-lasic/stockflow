<?php

namespace Tests\Feature\Auth;

use App\Actions\Users\DeactivateUser;
use App\Actions\Users\ReactivateUser;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SessionEnforcementTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_user_with_matching_session_version_can_access_dashboard(): void
    {
        $user = User::factory()->create([
            'session_version' => 7,
        ]);

        $this->signIn($user);

        $this->get(route('dashboard'))
            ->assertOk();

        $this->assertAuthenticatedAs($user);
    }

    #[DataProvider('invalidSessionVersionProvider')]
    public function test_invalid_session_version_revokes_authenticated_session(
        int|string|null $sessionVersion,
    ): void {
        $user = User::factory()->create([
            'session_version' => 7,
        ]);

        $this->signIn($user);

        if ($sessionVersion === null) {
            session()->forget('auth.session_version');
        } else {
            session()->put(
                'auth.session_version',
                $sessionVersion,
            );
        }

        session()->put('revocation_probe', 'sensitive-data');

        $this->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionMissing('auth.session_version')
            ->assertSessionMissing('revocation_probe');

        $this->assertGuest();
    }

    /**
     * @return array<string, array{int|string|null}>
     */
    public static function invalidSessionVersionProvider(): array
    {
        return [
            'missing version' => [null],
            'outdated version' => [6],
            'invalid version type' => ['7'],
        ];
    }

    public function test_inactive_account_cannot_access_dashboard_even_with_matching_session_version(): void
    {
        $user = User::factory()->create([
            'session_version' => 7,
        ]);

        $this->signIn($user);

        User::query()
            ->whereKey($user->id)
            ->update([
                'is_active' => false,
            ]);

        Auth::forgetGuards();

        $this->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionMissing('auth.session_version');

        $this->assertGuest();
    }

    public function test_reactivation_does_not_restore_previously_revoked_session(): void
    {
        $administrator = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $user = User::factory()->create([
            'session_version' => 7,
        ]);

        $this->signIn($user);

        $deactivate = new DeactivateUser;
        $reactivate = new ReactivateUser;

        $deactivate->handle($administrator, $user);
        $reactivate->handle($administrator, $user);

        $user->refresh();

        $this->assertTrue($user->is_active);
        $this->assertSame(8, $user->session_version);

        $currentRememberToken = $user->remember_token;

        Auth::forgetGuards();

        $this->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionMissing('auth.session_version');

        $this->assertGuest();

        $this->assertSame(
            $currentRememberToken,
            $user->refresh()->remember_token,
        );
    }

    public function test_active_unverified_user_can_access_email_verification_notice(): void
    {
        $user = User::factory()->unverified()->create([
            'session_version' => 7,
        ]);

        $this->signIn($user);

        $this->get(route('verification.notice'))
            ->assertOk();

        $this->assertAuthenticatedAs($user);
    }

    public function test_revoked_session_cannot_request_email_verification_notification(): void
    {
        Notification::fake();

        $administrator = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $user = User::factory()->unverified()->create([
            'session_version' => 7,
        ]);

        $this->signIn($user);

        $action = new DeactivateUser;
        $action->handle($administrator, $user);

        Auth::forgetGuards();

        $this->post(route('verification.send'))
            ->assertRedirect(route('login'));

        Notification::assertNothingSent();

        $this->assertGuest();
    }

    public function test_invalid_session_returns_unauthorized_for_json_request(): void
    {
        $user = User::factory()->create([
            'session_version' => 7,
        ]);

        $this->signIn($user);

        session()->put('auth.session_version', 6);

        $this->getJson(route('dashboard'))
            ->assertUnauthorized()
            ->assertSessionMissing('auth.session_version');

        $this->assertGuest();
    }

    private function signIn(User $user): void
    {
        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas(
                'auth.session_version',
                $user->session_version,
            );

        $this->assertAuthenticatedAs($user);

        Auth::forgetGuards();
    }
}
