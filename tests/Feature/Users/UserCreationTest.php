<?php

namespace Tests\Feature\Users;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserCreationTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_create_user_through_component(): void
    {
        Notification::fake();

        $administrator = User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($administrator);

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

        $administrator = User::factory()->create([
            'email' => 'admin@example.com',
            'role' => UserRole::Admin,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($administrator);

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
                '', 'employee@example.com', 'operator', 'name',
            ],
            'missing email' => [
                'Employee', '', 'operator', 'email',
            ],
            'invalid email' => [
                'Employee', 'invalid-email', 'operator', 'email',
            ],
            'duplicate email' => [
                'Employee', ' ADMIN@EXAMPLE.COM ', 'operator', 'email',
            ],
            'missing role' => [
                'Employee', 'employee@example.com', '', 'role',
            ],
            'invalid role' => [
                'Employee', 'employee@example.com', 'superadmin', 'role',
            ],
        ];
    }

    #[DataProvider('unauthorizedUsers')]
    public function test_unauthorized_user_cannot_access_creation_component(
        UserRole $role,
        bool $isActive,
        bool $isVerified,
    ): void {
        $user = User::factory()->create([
            'role' => $role,
            'is_active' => $isActive,
            'email_verified_at' => $isVerified ? now() : null,
        ]);

        $this->actingAs($user);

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

        $administrator = User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($administrator);

        $component = Livewire::test('pages::users.create')
            ->assertOk()
            ->set('name', 'Warehouse Employee')
            ->set('email', 'employee@example.com')
            ->set('role', UserRole::Operator->value);

        $administrator->role = UserRole::Manager;
        $administrator->save();

        $this->actingAs($administrator->fresh());

        $component
            ->call('createUser')
            ->assertForbidden();

        $this->assertDatabaseCount('users', 1);

        Notification::assertNothingSent();
    }
}
