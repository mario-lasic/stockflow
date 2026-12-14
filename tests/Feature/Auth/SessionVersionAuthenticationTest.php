<?php

namespace Tests\Feature\Auth;

use App\Actions\Users\DeactivateUser;
use App\Actions\Users\ReactivateUser;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Fortify;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SessionVersionAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('rememberProvider')]
    public function test_successful_login_stores_current_session_version(
        bool $remember,
    ): void {
        $user = User::factory()->create([
            'is_active' => true,
            'session_version' => 7,
        ]);

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
            'remember' => $remember,
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(
                route('dashboard', absolute: false),
            )
            ->assertSessionHas('auth.session_version', 7);

        $this->assertAuthenticatedAs($user);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function rememberProvider(): array
    {
        return [
            'standard login' => [false],
            'remember me login' => [true],
        ];
    }

    #[DataProvider('userRoleProvider')]
    public function test_inactive_user_cannot_authenticate(
        UserRole $role,
    ): void {
        $user = User::factory()->create([
            'role' => $role,
            'is_active' => false,
            'session_version' => 7,
        ]);

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
            'remember' => true,
        ]);

        $response
            ->assertSessionHasErrors([
                'email' => trans('auth.failed'),
            ])
            ->assertSessionMissing('auth.session_version');

        $this->assertGuest();
    }

    /**
     * @return array<string, array{UserRole}>
     */
    public static function userRoleProvider(): array
    {
        return [
            'administrator' => [UserRole::Admin],
            'manager' => [UserRole::Manager],
            'operator' => [UserRole::Operator],
        ];
    }

    public function test_active_unverified_user_can_authenticate(): void
    {
        $user = User::factory()->unverified()->create([
            'is_active' => true,
            'session_version' => 4,
        ]);

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertSessionHas('auth.session_version', 4);

        $this->assertAuthenticatedAs($user);
    }

    public function test_failed_authentication_does_not_store_session_version(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
            'session_version' => 7,
        ]);

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'incorrect-password',
        ]);

        $response
            ->assertSessionHasErrors([
                'email' => trans('auth.failed'),
            ])
            ->assertSessionMissing('auth.session_version');

        $this->assertGuest();
    }

    public function test_reactivated_user_can_authenticate_with_current_session_version(): void
    {
        $administrator = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $user = User::factory()->create([
            'is_active' => true,
            'session_version' => 7,
        ]);

        $deactivate = new DeactivateUser;
        $reactivate = new ReactivateUser;

        $deactivate->handle($administrator, $user);
        $reactivate->handle($administrator, $user);

        $user->refresh();

        $this->assertTrue($user->is_active);
        $this->assertSame(8, $user->session_version);

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertSessionHas('auth.session_version', 8);

        $this->assertAuthenticatedAs($user);
    }

    public function test_custom_authentication_callback_cannot_bypass_active_account_requirement(): void
    {
        $user = User::factory()->create([
            'is_active' => false,
            'session_version' => 7,
        ]);

        $originalCallback = Fortify::$authenticateUsingCallback;

        Fortify::authenticateUsing(static fn () => $user);

        try {
            $response = $this->post(route('login.store'), [
                'email' => $user->email,
                'password' => 'password',
            ]);

            $response
                ->assertSessionHasErrors([
                    'email' => trans('auth.failed'),
                ])
                ->assertSessionMissing('auth.session_version');

            $this->assertGuest();
        } finally {
            Fortify::$authenticateUsingCallback = $originalCallback;
        }
    }
}
