<?php

namespace Tests\Feature\Users;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class UserCreationTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_create_user_through_component(): void
    {
        Notification::fake();

        $administrator =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $this->actingAsWithValidSession($administrator);

        Livewire::test('pages::users.create')
            ->set('name', 'Warehouse Manager')
            ->set('email', 'manager@example.com')
            ->set('role', UserRole::Manager->value)
            ->call('createUser')
            ->assertHasNoErrors()
            ->assertRedirect(route('users.index'));

        $this->assertDatabaseCount('users', 2);

        $this->assertDatabaseHas('users', [
            'name' => 'Warehouse Manager',
            'email' => 'manager@example.com',
            'role' => UserRole::Manager->value,
            'is_active' => true,
            'email_verified_at' => null,
        ]);
    }

    #[DataProvider('invalidUserInput')]
    public function test_user_creation_rejects_invalid_input(
        string $name,
        string $email,
        string $role,
        string $expectedError,
    ): void {
        Notification::fake();

        $administrator =
            User::factory()
                ->create([
                    'email' => 'admin@example.com',
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $this->actingAsWithValidSession($administrator);

        Livewire::test('pages::users.create')
            ->set('name', $name)
            ->set('email', $email)
            ->set('role', $role)
            ->call('createUser')
            ->assertHasErrors([$expectedError]);

        $this->assertDatabaseCount('users', 1);

        Notification::assertNothingSent();
    }

    public static function invalidUserInput(): array
    {
        return [
            'missing name' => [
                '',
                'employee@example.com',
                'operator',
                'name',
            ],
            'missing email' => [
                'Employee',
                '',
                'operator',
                'email',
            ],
            'invalid email' => [
                'Employee',
                'invalid-email',
                'operator',
                'email',
            ],
            'duplicate email' => [
                'Employee',
                ' ADMIN@EXAMPLE.COM ',
                'operator',
                'email',
            ],
            'missing role' => [
                'Employee',
                'employee@example.com',
                '',
                'role',
            ],
            'invalid role' => [
                'Employee',
                'employee@example.com',
                'superadmin',
                'role',
            ],
        ];
    }

    #[DataProvider('unauthorizedUsers')]
    public function test_unauthorized_user_cannot_access_creation_component(
        UserRole $role,
        bool $isActive,
        bool $isVerified,
    ): void {
        $user =
            User::factory()
                ->create([
                    'role' => $role,
                    'is_active' => $isActive,
                    'email_verified_at' => $isVerified ? now() : null,
                ]);

        $this->actingAsWithValidSession($user);

        Livewire::test('pages::users.create')
            ->assertForbidden();

        $this->assertDatabaseCount('users', 1);
    }

    public static function unauthorizedUsers(): array
    {
        return [
            'manager' => [UserRole::Manager, true, true],
            'operator' => [UserRole::Operator, true, true],
            'inactive administrator' => [UserRole::Admin, false, true],
            'unverified administrator' => [UserRole::Admin, true, false],
        ];
    }

    public function test_administrator_cannot_create_user_after_losing_administrator_role(): void
    {
        Notification::fake();

        $administrator =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $this->actingAsWithValidSession($administrator);

        $component = Livewire::test('pages::users.create')
            ->assertOk()
            ->set('name', 'Warehouse Employee')
            ->set('email', 'employee@example.com')
            ->set('role', UserRole::Operator->value);

        $administrator->role = UserRole::Manager;
        $administrator->save();

        $this->actingAsWithValidSession($administrator->fresh());

        $component
            ->call('createUser')
            ->assertForbidden();

        $this->assertDatabaseCount('users', 1);

        Notification::assertNothingSent();
    }

    public function test_password_setup_link_is_sent_after_user_creation(): void
    {
        Notification::fake();

        $administrator =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $this->actingAsWithValidSession($administrator);

        Livewire::test('pages::users.create')
            ->set('name', 'Warehouse Employee')
            ->set('email', 'employee@example.com')
            ->set('role', UserRole::Operator->value)
            ->call('createUser')
            ->assertHasNoErrors()
            ->assertRedirect(route('users.index'));

        $user = User::where('email', 'employee@example.com')
            ->sole();

        Notification::assertSentTo(
            $user,
            ResetPassword::class,
        );

        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);
        $this->assertSame(
            'setup_sent',
            session('user_creation_status'),
        );
    }

    public function test_user_account_is_preserved_when_password_setup_delivery_fails(): void
    {
        $administrator =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        Password::shouldReceive('sendResetLink')
            ->once()
            ->with(['email' => 'employee@example.com'])
            ->andThrow(new TransportException('SMTP unavailable.'));

        $this->actingAsWithValidSession($administrator);

        Livewire::test('pages::users.create')
            ->set('name', 'Warehouse Employee')
            ->set('email', 'employee@example.com')
            ->set('role', UserRole::Operator->value)
            ->call('createUser')
            ->assertHasNoErrors()
            ->assertRedirect(route('users.index'));

        $this->assertDatabaseCount('users', 2);

        $this->assertDatabaseHas('users', [
            'name' => 'Warehouse Employee',
            'email' => 'employee@example.com',
            'role' => UserRole::Operator->value,
            'is_active' => true,
            'email_verified_at' => null,
        ]);

        $this->assertSame(
            'setup_failed',
            session('user_creation_status'),
        );
    }

    #[DataProvider('unsuccessfulPasswordSetupStatuses')]
    public function test_user_account_is_preserved_when_password_broker_returns_failure(
        string $status,
    ): void {
        $administrator = User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        Password::shouldReceive('sendResetLink')
            ->once()
            ->with(['email' => 'employee@example.com'])
            ->andReturn($status);

        $this->actingAsWithValidSession($administrator);

        Livewire::test('pages::users.create')
            ->set('name', 'Warehouse Employee')
            ->set('email', 'employee@example.com')
            ->set('role', UserRole::Operator->value)
            ->call('createUser')
            ->assertHasNoErrors()
            ->assertRedirect(route('users.index'));

        $this->assertDatabaseCount('users', 2);

        $this->assertDatabaseHas('users', [
            'name' => 'Warehouse Employee',
            'email' => 'employee@example.com',
            'role' => UserRole::Operator->value,
            'is_active' => true,
            'email_verified_at' => null,
        ]);

        $this->assertSame(
            'setup_failed',
            session('user_creation_status'),
        );
    }

    public static function unsuccessfulPasswordSetupStatuses(): array
    {
        return [
            'reset throttled' => [Password::ResetThrottled],
            'invalid user' => [Password::InvalidUser],
        ];
    }
}
