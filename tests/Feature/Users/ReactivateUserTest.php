<?php

namespace Tests\Feature\Users;

use App\Actions\Users\ReactivateUser;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReactivateUserTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('accountStateProvider')]
    public function test_administrator_can_reactivate_user_without_changing_other_account_attributes(
        UserRole $role,
        bool $verified,
    ): void {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $target = User::factory()->create([
            'role' => $role,
            'is_active' => false,
            'email_verified_at' => $verified ? now() : null,
            'remember_token' => null,
        ]);

        $originalName = $target->name;
        $originalEmail = $target->email;
        $originalPassword = $target->password;
        $originalVerifiedAt = $target->email_verified_at;

        $action = new ReactivateUser;

        $action->handle($actor, $target);

        $target->refresh();

        $this->assertTrue($target->is_active);
        $this->assertSame($role, $target->role);
        $this->assertSame($originalName, $target->name);
        $this->assertSame($originalEmail, $target->email);
        $this->assertSame($originalPassword, $target->password);
        $this->assertEquals(
            $originalVerifiedAt,
            $target->email_verified_at,
        );
        $this->assertNull($target->remember_token);
        $this->assertSame(
            $role === UserRole::Admin && $verified,
            $target->isEligibleAdministrator(),
        );
        $this->assertTrue(
            $actor->refresh()->isEligibleAdministrator(),
        );
    }

    /**
     * @return array<string, array{UserRole, bool}>
     */
    public static function accountStateProvider(): array
    {
        return [
            'verified operator' => [
                UserRole::Operator,
                true,
            ],
            'unverified operator' => [
                UserRole::Operator,
                false,
            ],
            'verified manager' => [
                UserRole::Manager,
                true,
            ],
            'unverified manager' => [
                UserRole::Manager,
                false,
            ],
            'verified administrator' => [
                UserRole::Admin,
                true,
            ],
            'unverified administrator' => [
                UserRole::Admin,
                false,
            ],
        ];
    }

    #[DataProvider('unauthorizedActorProvider')]
    public function test_unauthorized_actor_cannot_reactivate_user(
        UserRole $role,
        bool $active,
        bool $verified,
    ): void {
        User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $actor = User::factory()->create([
            'role' => $role,
            'is_active' => $active,
            'email_verified_at' => $verified ? now() : null,
        ]);

        $target = User::factory()->create([
            'is_active' => false,
            'remember_token' => null,
        ]);

        $action = new ReactivateUser;

        try {
            $action->handle($actor, $target);

            $this->fail('AuthorizationException expected.');
        } catch (AuthorizationException) {
            // Expected exception.
        }

        $this->assertFalse($target->refresh()->is_active);
        $this->assertNull($target->remember_token);
    }

    /**
     * @return array<string, array{UserRole, bool, bool}>
     */
    public static function unauthorizedActorProvider(): array
    {
        return [
            'operator' => [
                UserRole::Operator,
                true,
                true,
            ],
            'manager' => [
                UserRole::Manager,
                true,
                true,
            ],
            'inactive administrator' => [
                UserRole::Admin,
                false,
                true,
            ],
            'unverified administrator' => [
                UserRole::Admin,
                true,
                false,
            ],
        ];
    }

    #[DataProvider('revokedPrivilegesProvider')]
    public function test_reactivation_uses_current_actor_permissions(
        array $changes,
    ): void {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $target = User::factory()->create([
            'is_active' => false,
        ]);

        User::query()
            ->whereKey($actor->id)
            ->update($changes);

        $action = new ReactivateUser;

        try {
            $action->handle($actor, $target);

            $this->fail('AuthorizationException expected.');
        } catch (AuthorizationException) {
            // Expected exception.
        }

        $this->assertFalse($target->refresh()->is_active);
    }

    /**
     * @return array<string, array{array<string, string|bool|null>}>
     */
    public static function revokedPrivilegesProvider(): array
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
            'email verification revoked' => [
                ['email_verified_at' => null],
            ],
        ];
    }

    public function test_inactive_administrator_cannot_reactivate_own_account(): void
    {
        User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $actor = User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => false,
        ]);

        $action = new ReactivateUser;

        try {
            $action->handle($actor, $actor);

            $this->fail('AuthorizationException expected.');
        } catch (AuthorizationException) {
            // Expected exception.
        }

        $this->assertFalse($actor->refresh()->is_active);
    }

    public function test_reactivation_uses_current_target_state(): void
    {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $target = User::factory()->create([
            'is_active' => true,
        ]);

        User::query()
            ->whereKey($target->id)
            ->update([
                'is_active' => false,
                'remember_token' => null,
            ]);

        $action = new ReactivateUser;

        $action->handle($actor, $target);

        $this->assertTrue($target->refresh()->is_active);
        $this->assertNull($target->remember_token);
    }

    public function test_reactivating_an_active_user_preserves_account_state(): void
    {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $target = User::factory()->create([
            'role' => UserRole::Operator,
            'is_active' => true,
        ]);

        $originalAttributes = $target->getAttributes();

        $action = new ReactivateUser;

        $action->handle($actor, $target);

        $this->assertTrue($target->refresh()->is_active);
        $this->assertEquals(
            $originalAttributes,
            $target->getAttributes(),
        );
    }

    public function test_reactivating_an_active_user_preserves_transaction_boundary_without_saving(): void
    {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $target = User::factory()->create([
            'is_active' => true,
        ]);

        Event::fake([
            'eloquent.saving: '.User::class,
        ]);

        $initialTransactionLevel = DB::transactionLevel();

        DB::beginTransaction();

        try {
            $expectedTransactionLevel = DB::transactionLevel();

            $action = new ReactivateUser;

            $action->handle($actor, $target);

            $this->assertSame(
                $expectedTransactionLevel,
                DB::transactionLevel(),
            );

            Event::assertNotDispatched(
                'eloquent.saving: '.User::class,
            );
        } finally {
            if (DB::transactionLevel() > $initialTransactionLevel) {
                DB::rollBack($initialTransactionLevel);
            }
        }
    }
}
