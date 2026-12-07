<?php

namespace Tests\Feature\Users;

use App\Actions\Users\CreateUser;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CreateUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_cannot_create_user(): void
    {
        $manager =
            User::factory()
                ->create([
                    'role' => UserRole::Manager,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $name = 'Warehouse Operator';
        $email = 'operator@example.com';
        $role = UserRole::Operator;

        $action = new CreateUser;

        try {
            $action->handle($manager, $name, $email, $role);

            $this->fail('AuthorizationException should have been thrown.');
        } catch (AuthorizationException) {
            // Expected Authorization Exception
        }
        $this->assertDatabaseMissing('users', [
            'name' => $name,
            'email' => $email,
        ]);
        $this->assertDatabaseCount('users', 1);
    }

    #[DataProvider('userRoles')]
    public function test_administrator_can_create_user(
        UserRole $role,
    ): void {
        $administrator =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $name = 'Warehouse Admin';
        $email = 'warehouse@admin.test';

        $action = new CreateUser;
        $user = $action->handle($administrator, $name, $email, $role);
        $this->assertNotNull($user);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => $name,
            'email' => $email,
            'role' => $role->value,
            'is_active' => true,
            'email_verified_at' => null,
        ]);
        $this->assertSame($name, $user->name);
        $this->assertSame($email, $user->email);
        $this->assertSame($role, $user->role);
        $this->assertTrue($user->is_active);
        $this->assertNull($user->email_verified_at);
        $this->assertTrue(Hash::isHashed($user->password));
        $this->assertDatabaseCount('users', 2);
    }

    public function test_empty_name_is_rejected(): void
    {
        $administrator =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $name = '';
        $email = 'Warehouse@manager.test';
        $role = UserRole::Manager;
        $action = new CreateUser;

        try {
            $action->handle($administrator, $name, $email, $role);
            $this->fail('ValidationException should have been thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('name', $exception->errors());
        }
        $this->assertDatabaseMissing('users', [
            'email' => $email,
        ]);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_invalid_email_is_rejected(): void
    {
        $administrator =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $name = 'Warehouse Manager';
        $email = 'warehouseemail';
        $role = UserRole::Manager;
        $action = new CreateUser;
        try {
            $action->handle($administrator, $name, $email, $role);
            $this->fail('ValidationException should have been thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }
        $this->assertDatabaseMissing('users', [
            'name' => $name,
        ]);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_duplicate_email_is_rejected(): void
    {
        $administrator =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $existingUser =
            User::factory()
                ->create([
                    'email' => 'operator@example.com',
                ]);

        $name = 'Warehouse Operator';
        $email = $existingUser->email;
        $role = UserRole::Operator;

        $action = new CreateUser;

        try {
            $action->handle($administrator, $name, $email, $role);
            $this->fail('ValidationException should have been thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }

        $this->assertDatabaseCount('users', 2);
    }

    public function test_email_is_normalized_before_user_creation(): void
    {
        $administrator = User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $name = 'Warehouse Operator';
        $email = ' Operator@Example.com ';
        $expectedEmail = 'operator@example.com';
        $role = UserRole::Operator;

        $action = new CreateUser;
        $user = $action->handle($administrator, $name, $email, $role);
        $this->assertSame($expectedEmail, $user->email);
        $this->assertDatabaseHas('users', [
            'email' => $expectedEmail,
        ]);
    }

    public function test_duplicate_email_is_rejected_regardless_of_case(): void
    {
        $administrator =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $existingUser =
            User::factory()
                ->create([
                    'email' => 'operator@example.com',
                ]);

        $name = 'Warehouse Operator';
        $email = 'Operator@example.com';
        $role = UserRole::Operator;

        $action = new CreateUser;
        try {
            $action->handle($administrator, $name, $email, $role);
            $this->fail('ValidationException should have been thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }

        $this->assertDatabaseCount('users', 2);
    }

    public function test_duplicate_email_with_surrounding_whitespace_is_rejected(): void
    {
        $administrator =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $existingUser =
            User::factory()
                ->create([
                    'email' => 'operator@example.com',
                ]);

        $name = 'Warehouse Operator';
        $email = ' operator@example.com';
        $role = UserRole::Operator;

        $action = new CreateUser;
        try {
            $action->handle($administrator, $name, $email, $role);
            $this->fail('ValidationException should have been thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }

        $this->assertDatabaseCount('users', 2);
    }

    public static function userRoles(): array
    {
        return [
            'administrator' => [UserRole::Admin],
            'manager' => [UserRole::Manager],
            'operator' => [UserRole::Operator],
        ];
    }
}
