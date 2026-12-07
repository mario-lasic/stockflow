<?php

namespace Tests\Feature\Auth;

use App\Actions\Users\CreateUser;
use App\Actions\Users\SendPasswordSetupLink;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class InitialPasswordSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_created_user_can_establish_password_and_authenticate(): void
    {
        Notification::fake();

        $administrator =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $user = app(CreateUser::class)->handle(
            $administrator,
            'Warehouse Operator',
            'operator@example.com',
            UserRole::Operator,
        );

        $originalPasswordHash = $user->password;
        $newPassword = 'NewSecurePassword123!';

        app(SendPasswordSetupLink::class)->handle(
            $administrator,
            $user,
        );
        $notification =
            Notification::sent($user, ResetPassword::class)
                ->sole();

        $this->assertGuest();
        $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        $user->refresh();

        $this->assertNull($user->email_verified_at);
        $this->assertNotSame($originalPasswordHash, $user->password);
        $this->assertTrue(Hash::check($newPassword, $user->password));
        $this->assertGuest();

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => $newPassword,
        ])
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);

        $this->assertSame(UserRole::Operator, $user->role);
        $this->assertTrue($user->is_active);

        $this->get(route('dashboard'))
            ->assertRedirect(route('verification.notice'));
    }

    public function test_expired_password_setup_token_is_rejected(): void
    {
        Notification::fake();

        $administrator =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $user = app(CreateUser::class)->handle(
            $administrator,
            'Warehouse Operator',
            'operator@example.com',
            UserRole::Operator,
        );

        $originalPasswordHash = $user->password;
        $newPassword = 'NewSecurePassword123!';

        app(SendPasswordSetupLink::class)->handle(
            $administrator,
            $user,
        );
        $notification =
            Notification::sent($user, ResetPassword::class)
                ->sole();
        $this->travel(61)
            ->minutes();
        $this->assertGuest();
        $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ])
            ->assertSessionHasErrors(['email']);
        $user->refresh();
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertGuest();

        $this->travelBack();
    }

    public function test_consumed_password_setup_token_cannot_be_reused(): void
    {
        Notification::fake();

        $administrator =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $user = app(CreateUser::class)->handle(
            $administrator,
            'Warehouse Operator',
            'operator@example.com',
            UserRole::Operator,
        );

        $firstPassword = 'FirstSecurePassword123!';
        $secondPassword = 'SecondSecurePassword456!';

        app(SendPasswordSetupLink::class)->handle(
            $administrator,
            $user,
        );
        $notification =
            Notification::sent($user, ResetPassword::class)
                ->sole();

        $this->assertGuest();
        $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => $firstPassword,
            'password_confirmation' => $firstPassword,
        ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        $user->refresh();
        $this->assertTrue(Hash::check($firstPassword, $user->password));
        $this->assertDatabaseMissing('password_reset_tokens', [
            'email' => $user->email,
        ]);

        $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => $secondPassword,
            'password_confirmation' => $secondPassword,
        ])
            ->assertSessionHasErrors([
                'email' => __('passwords.token'),
            ]);
        $user->refresh();
        $this->assertTrue(Hash::check($firstPassword, $user->password));
        $this->assertFalse(Hash::check($secondPassword, $user->password));
        $this->assertGuest();
    }
}
