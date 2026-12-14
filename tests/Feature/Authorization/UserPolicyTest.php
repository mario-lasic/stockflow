<?php

namespace Tests\Feature\Authorization;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'role' => UserRole::Admin,
            'is_active' => true,
            'email_verified_at' => now(),
        ], $overrides));
    }

    public function test_active_verified_administrator_can_create_users(): void
    {
        $administrator = $this->makeUser();
        $this->assertTrue(
            Gate::forUser($administrator)->allows('create', User::class)
        );
    }

    public function test_manager_cannot_create_users(): void
    {
        $manager = $this->makeUser(['role' => UserRole::Manager]);

        $this->assertFalse(
            Gate::forUser($manager)->allows('create', User::class)
        );
    }

    public function test_operator_cannot_create_users(): void
    {
        $operator = $this->makeUser(['role' => UserRole::Operator]);

        $this->assertFalse(
            Gate::forUser($operator)->allows('create', User::class)
        );
    }

    public function test_inactive_administrator_cannot_create_users(): void
    {
        $administrator = $this->makeUser(['is_active' => false]);

        $this->assertFalse(
            Gate::forUser($administrator)->allows('create', User::class)
        );
    }

    public function test_unverified_administrator_cannot_create_users(): void
    {
        $administrator = $this->makeUser(['email_verified_at' => null]);

        $this->assertFalse(
            Gate::forUser($administrator)->allows('create', User::class)
        );
    }

    public function test_guest_cannot_create_users(): void
    {
        $this->assertFalse(
            Gate::forUser(null)->allows('create', User::class)
        );
    }

    public function test_active_verified_administrator_can_view_users(): void
    {
        $user = User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $this->assertTrue(
            Gate::forUser($user)->allows('view-any', User::class)
        );
    }

    #[DataProvider('unauthorizedViewAnyUsers')]
    public function test_unauthorized_user_cannot_view_users(
        UserRole $role,
        bool $isActive,
        bool $isVerified,
    ): void {
        $user = User::factory()->create([
            'role' => $role,
            'is_active' => $isActive,
            'email_verified_at' => $isVerified ? now() : null,
        ]);

        $this->assertFalse(Gate::forUser($user)->allows('view-any', User::class));
    }

    public static function unauthorizedViewAnyUsers(): array
    {
        return [
            'manager' => [UserRole::Manager, true, true],
            'operator' => [UserRole::Operator, true, true],
            'inactive administrator' => [UserRole::Admin, false, true],
            'unverified administrator' => [UserRole::Admin, true, false],
        ];
    }

    public function test_guest_cannot_view_users(): void
    {
        $this->assertFalse(Gate::forUser(null)->allows('view-any', User::class));
    }
}
