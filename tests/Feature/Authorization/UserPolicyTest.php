<?php

namespace Tests\Feature\Authorization;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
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
}
