<?php

namespace Tests\Feature\Navigation;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdministrativeNavigationTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('navigationVisibilityData')]
    public function test_administrative_navigation_visibility(
        UserRole $role,
        bool $expectedVisibility,
    ): void {
        $user = User::factory()->create([
            'role' => $role,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAsWithValidSession($user)
            ->get(route('dashboard'));

        $response->assertOk();

        if ($expectedVisibility) {
            $response->assertSee(
                'data-test="administration-users-link"',
                false,
            );
        } else {
            $response->assertDontSee(
                'data-test="administration-users-link"',
                false,
            );
        }
    }

    public static function navigationVisibilityData(): array
    {
        return [
            'administrator' => [UserRole::Admin, true],
            'manager' => [UserRole::Manager, false],
            'operator' => [UserRole::Operator, false],
        ];
    }
}
