<?php

namespace Tests\Feature\Users;

use App\Actions\Users\DeactivateUser;
use App\Enums\UserRole;
use App\Exceptions\Users\LastEligibleAdministratorException;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DeactivateUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_deactivate_an_operator(): void
    {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $target = User::factory()->create([
            'role' => UserRole::Operator,
        ]);

        $action = new DeactivateUser;

        $action->handle($actor, $target);

        $this->assertDatabaseHas('users', [
            'id' => $target->id,
            'is_active' => false,
        ]);

        $this->assertTrue($actor->refresh()->is_active);
    }

    public function test_administrator_can_deactivate_own_account_when_another_eligible_administrator_exists(): void
    {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $remainingAdministrator = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $action = new DeactivateUser;

        $action->handle($actor, $actor);

        $this->assertFalse($actor->refresh()->is_active);
        $this->assertTrue(
            $remainingAdministrator->refresh()->is_active,
        );
        $this->assertTrue(
            $remainingAdministrator->hasVerifiedEmail(),
        );
    }

    public function test_last_eligible_administrator_cannot_deactivate_own_account(): void
    {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $action = new DeactivateUser;

        try {
            $action->handle($actor, $actor);

            $this->fail(
                'LastEligibleAdministratorException expected.',
            );
        } catch (LastEligibleAdministratorException) {
            // Expected exception.
        }

        $this->assertTrue($actor->refresh()->is_active);
        $this->assertSame(UserRole::Admin, $actor->role);
        $this->assertTrue($actor->hasVerifiedEmail());
    }

    #[DataProvider('ineligibleAdministratorProvider')]
    public function test_ineligible_administrator_does_not_satisfy_continuity(
        bool $isActive,
        bool $isVerified,
    ): void {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => $isActive,
            'email_verified_at' => $isVerified ? now() : null,
        ]);

        $action = new DeactivateUser;

        try {
            $action->handle($actor, $actor);

            $this->fail(
                'LastEligibleAdministratorException expected.',
            );
        } catch (LastEligibleAdministratorException) {
            // Expected exception.
        }

        $this->assertTrue($actor->refresh()->is_active);
        $this->assertSame(UserRole::Admin, $actor->role);
    }

    /**
     * @return array<string, array{bool, bool}>
     */
    public static function ineligibleAdministratorProvider(): array
    {
        return [
            'inactive administrator' => [false, true],
            'unverified administrator' => [true, false],
        ];
    }

    public function test_administrator_who_has_lost_privileges_cannot_deactivate_users(): void
    {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $target = User::factory()->create([
            'role' => UserRole::Operator,
        ]);

        User::query()
            ->whereKey($actor->id)
            ->update([
                'role' => UserRole::Manager->value,
            ]);

        $action = new DeactivateUser;

        try {
            $action->handle($actor, $target);

            $this->fail(
                'AuthorizationException expected.',
            );
        } catch (AuthorizationException) {
            // Expected exception.
        }

        $this->assertTrue($target->refresh()->is_active);
    }

    public function test_last_eligible_administrator_can_deactivate_an_unverified_administrator(): void
    {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $target = User::factory()->unverified()->create([
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);

        $action = new DeactivateUser;

        $action->handle($actor, $target);

        $this->assertFalse($target->refresh()->is_active);
        $this->assertTrue($actor->refresh()->is_active);
        $this->assertTrue($actor->hasVerifiedEmail());
    }

    public function test_deactivating_an_inactive_administrator_does_not_violate_continuity(): void
    {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $target = User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => false,
        ]);

        $action = new DeactivateUser;

        $action->handle($actor, $target);

        $this->assertFalse($target->refresh()->is_active);
        $this->assertTrue($actor->refresh()->is_active);
        $this->assertTrue($actor->hasVerifiedEmail());
    }
}
