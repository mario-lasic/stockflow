<?php

namespace Tests\Feature\Users;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_user_creation_page(): void
    {
        $this->actingAsGuest()
            ->get(route('users.create'))
            ->assertRedirect(route('login'));
    }

    public function test_unverified_administrator_cannot_access_user_creation_page(): void
    {
        $user = User::factory()
            ->unverified()
            ->create([
                'role' => UserRole::Admin,
                'is_active' => true,
            ]);
        $this->actingAsWithValidSession($user)
            ->get(route('users.create'))
            ->assertRedirect(route('verification.notice'));
    }

    public function test_manager_cannot_access_user_creation_page(): void
    {
        $user =
            User::factory()
                ->create([
                    'role' => UserRole::Manager,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);
        $this->actingAsWithValidSession($user);
        $this->get(route('users.create'))
            ->assertForbidden();
    }

    public function test_operator_cannot_access_user_creation_page(): void
    {
        $user =
            User::factory()
                ->create([
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);
        $this->actingAsWithValidSession($user);
        $this->get(route('users.create'))
            ->assertForbidden();
    }

    public function test_inactive_administrator_cannot_access_user_creation_page(): void
    {
        $user =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => false,
                    'email_verified_at' => now(),
                ]);
        $this->actingAsWithValidSession($user);
        $this->get(route('users.create'))
            ->assertRedirect(route('login'));
    }

    public function test_active_verified_administrator_can_access_user_creation_page(): void
    {
        $user =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);
        $this->actingAsWithValidSession($user);
        $this->get(route('users.create'))
            ->assertOk()
            ->assertSee('Create user');
    }

    public function test_active_verified_administrator_can_access_user_directory(): void
    {
        $user =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);
        $this->actingAsWithValidSession($user);
        $this->get(route('users.index'))
            ->assertOk()
            ->assertSee('Users');
    }

    public function test_guest_cannot_access_user_directory(): void
    {
        $this->actingAsGuest()
            ->get(route('users.index'))
            ->assertRedirect(route('login'));
    }

    public function test_unverified_administrator_cannot_access_user_directory(): void
    {
        $user =
            User::factory()
                ->unverified()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                ]);

        $this->actingAsWithValidSession($user);
        $this->get(route('users.index'))
            ->assertRedirect(route('verification.notice'));
    }

    #[DataProvider('unauthorizedDirectoryUsers')]
    public function test_unauthorized_user_cannot_access_user_directory(
        UserRole $role,
        bool $isActive,
    ): void {
        $user =
            User::factory()
                ->create([
                    'role' => $role,
                    'is_active' => $isActive,
                    'email_verified_at' => now(),
                ]);
        $this->actingAsWithValidSession($user);

        $response = $this->get(route('users.index'));

        if (! $isActive) {
            $response->assertRedirect(route('login'));

            $this->assertGuest();

            return;
        }

        $response->assertForbidden();

        $this->assertAuthenticatedAs($user);
    }

    public static function unauthorizedDirectoryUsers(): array
    {
        return [
            'manager' => [UserRole::Manager, true],
            'operator' => [UserRole::Operator, true],
            'inactive administrator' => [UserRole::Admin, false],
        ];
    }
}
