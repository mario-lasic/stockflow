<?php

namespace Tests\Feature\Users;

use App\Actions\Users\CreateUser;
use App\Actions\Users\SendPasswordSetupLink;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class SendPasswordSetupLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_send_password_setup_link(): void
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

        $action = new SendPasswordSetupLink;

        $result = $action->handle($administrator, $user);
        $this->assertSame(Password::ResetLinkSent, $result);
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);
        $this->assertNull($user->fresh()->email_verified_at);
        Notification::assertSentTo($user->fresh(), ResetPassword::class);
    }

    public function test_manager_cannot_send_password_setup_link(): void
    {
        Notification::fake();
        $manager =
            User::factory()
                ->create([
                    'role' => UserRole::Manager,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);
        $user =
            User::factory()
                ->create(['role' => UserRole::Operator]);

        $action = new SendPasswordSetupLink;
        try {
            $action->handle($manager, $user);

            $this->fail('AuthorizationException should have been thrown.');
        } catch (AuthorizationException) {
            // AuthorizationException Expected
        }
        Notification::assertNothingSent();
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_password_setup_link_requests_are_throttled(): void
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

        $action = new SendPasswordSetupLink;

        $result = $action->handle($administrator, $user);
        $secondResult = $action->handle($administrator, $user);
        $this->assertSame(Password::ResetLinkSent, $result);
        $this->assertSame(Password::ResetThrottled, $secondResult);
        $this->assertDatabaseCount('password_reset_tokens', 1);
        Notification::assertSentToTimes($user, ResetPassword::class, 1);
    }

    public function test_account_is_preserved_when_password_setup_delivery_fails(): void
    {
        $administrator = User::factory()->create([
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

        Password::shouldReceive('sendResetLink')
            ->once()
            ->with(['email' => $user->email])
            ->andThrow(
                new TransportException('Mail transport unavailable.')
            );

        $action = new SendPasswordSetupLink;

        try {
            $action->handle($administrator, $user);

            $this->fail('TransportException was not thrown.');
        } catch (TransportException) {
            // Expected transport failure.
        }
        $user->refresh();
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseHas('users', [
            'id' => $administrator->id,
            'email' => $administrator->email,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'email' => $user->email,
        ]);
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertTrue($user->is_active);
        $this->assertNull($user->email_verified_at);
        $this->assertSame(UserRole::Operator, $user->role);
    }
}
