<?php

namespace Tests\Feature\Users;

use App\Actions\Users\ChangeUserRole;
use App\Enums\UserRole;
use App\Exceptions\Users\LastEligibleAdministratorException;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ChangeUserRoleTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('roleTransitionProvider')]
    public function test_administrator_can_change_user_role(
        UserRole $currentRole,
        UserRole $newRole,
    ): void {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $target = User::factory()->create([
            'role' => $currentRole,
        ]);

        $action = new ChangeUserRole;

        $action->handle($actor, $target, $newRole);

        $this->assertSame(
            $newRole,
            $target->refresh()->role,
        );
        $this->assertTrue($target->is_active);
        $this->assertTrue($target->hasVerifiedEmail());
        $this->assertTrue(
            $actor->refresh()->isEligibleAdministrator(),
        );
    }

    /**
     * @return array<string, array{UserRole, UserRole}>
     */
    public static function roleTransitionProvider(): array
    {
        return [
            'operator to manager' => [
                UserRole::Operator,
                UserRole::Manager,
            ],
            'manager to operator' => [
                UserRole::Manager,
                UserRole::Operator,
            ],
            'operator to admin' => [
                UserRole::Operator,
                UserRole::Admin,
            ],
            'admin to manager' => [
                UserRole::Admin,
                UserRole::Manager,
            ],
            'admin to operator' => [
                UserRole::Admin,
                UserRole::Operator,
            ],
        ];
    }

    public function test_administrator_can_demote_own_account_when_another_eligible_administrator_exists(): void
    {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $remainingAdministrator = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $action = new ChangeUserRole;

        $action->handle($actor, $actor, UserRole::Manager);

        $this->assertSame(
            UserRole::Manager,
            $actor->refresh()->role,
        );
        $this->assertTrue(
            $remainingAdministrator->refresh()
                ->isEligibleAdministrator(),
        );
    }

    #[DataProvider('demotionRoleProvider')]
    public function test_last_eligible_administrator_cannot_demote_own_account(
        UserRole $newRole,
    ): void {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $action = new ChangeUserRole;

        try {
            $action->handle($actor, $actor, $newRole);

            $this->fail(
                'LastEligibleAdministratorException expected.',
            );
        } catch (LastEligibleAdministratorException) {
            // Expected exception.
        }

        $this->assertTrue(
            $actor->refresh()->isEligibleAdministrator(),
        );
    }

    /**
     * @return array<string, array{UserRole}>
     */
    public static function demotionRoleProvider(): array
    {
        return [
            'manager' => [UserRole::Manager],
            'operator' => [UserRole::Operator],
        ];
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

        $action = new ChangeUserRole;

        try {
            $action->handle(
                $actor,
                $actor,
                UserRole::Manager,
            );

            $this->fail(
                'LastEligibleAdministratorException expected.',
            );
        } catch (LastEligibleAdministratorException) {
            // Expected exception.
        }

        $this->assertTrue(
            $actor->refresh()->isEligibleAdministrator(),
        );
    }

    #[DataProvider('ineligibleAdministratorProvider')]
    public function test_last_eligible_administrator_can_demote_an_ineligible_administrator(
        bool $isActive,
        bool $isVerified,
    ): void {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $target = User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => $isActive,
            'email_verified_at' => $isVerified ? now() : null,
        ]);

        $action = new ChangeUserRole;

        $action->handle(
            $actor,
            $target,
            UserRole::Manager,
        );

        $this->assertSame(
            UserRole::Manager,
            $target->refresh()->role,
        );
        $this->assertSame($isActive, $target->is_active);
        $this->assertSame(
            $isVerified,
            $target->hasVerifiedEmail(),
        );
        $this->assertTrue(
            $actor->refresh()->isEligibleAdministrator(),
        );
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

    public function test_last_eligible_administrator_can_retain_existing_role(): void
    {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $action = new ChangeUserRole;

        $action->handle($actor, $actor, UserRole::Admin);

        $this->assertTrue(
            $actor->refresh()->isEligibleAdministrator(),
        );
    }

    #[DataProvider('revokedEligibilityProvider')]
    public function test_actor_who_has_lost_eligibility_cannot_change_user_roles(
        array $changes,
    ): void {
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
            ->update($changes);

        $action = new ChangeUserRole;

        try {
            $action->handle(
                $actor,
                $target,
                UserRole::Manager,
            );

            $this->fail('AuthorizationException expected.');
        } catch (AuthorizationException) {
            // Expected exception.
        }

        $this->assertSame(
            UserRole::Operator,
            $target->refresh()->role,
        );
    }

    /**
     * @return array<string, array{array<string, string|bool|null>}>
     */
    public static function revokedEligibilityProvider(): array
    {
        return [
            'demoted to manager' => [
                ['role' => UserRole::Manager->value],
            ],
            'demoted to operator' => [
                ['role' => UserRole::Operator->value],
            ],
            'deactivated' => [
                ['is_active' => false],
            ],
            'unverified email' => [
                ['email_verified_at' => null],
            ],
        ];
    }

    public function test_continuity_check_uses_current_target_state(): void
    {
        $target = User::factory()->create([
            'role' => UserRole::Operator,
        ]);

        User::query()
            ->whereKey($target->id)
            ->update([
                'role' => UserRole::Admin->value,
            ]);

        $actor = User::query()->findOrFail($target->id);

        $action = new ChangeUserRole;

        try {
            $action->handle(
                $actor,
                $target,
                UserRole::Operator,
            );

            $this->fail(
                'LastEligibleAdministratorException expected.',
            );
        } catch (LastEligibleAdministratorException) {
            // Expected exception.
        }

        $this->assertTrue(
            $target->refresh()->isEligibleAdministrator(),
        );
    }
}
