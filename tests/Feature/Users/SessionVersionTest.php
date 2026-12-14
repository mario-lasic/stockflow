<?php

namespace Tests\Feature\Users;

use App\Actions\Users\ChangeUserRole;
use App\Actions\Users\DeactivateUser;
use App\Actions\Users\ReactivateUser;
use App\Enums\UserRole;
use App\Exceptions\Users\LastEligibleAdministratorException;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SessionVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_user_has_initial_session_version(): void
    {
        $user =
            User::factory()
                ->create();

        $this->assertSame(
            1,
            $user->refresh()->session_version,
        );
    }

    public function test_database_provides_default_session_version(): void
    {
        $attributes =
            User::factory()
                ->raw();

        $userId = DB::table('users')
            ->insertGetId($attributes);

        $this->assertDatabaseHas('users', [
            'id' => $userId,
            'session_version' => 1,
        ]);
    }

    public function test_session_version_can_be_persisted(): void
    {
        $user =
            User::factory()
                ->create([
                    'session_version' => 7,
                ]);

        $this->assertSame(
            7,
            $user->refresh()->session_version,
        );
    }

    public function test_unsaved_user_has_initial_session_version(): void
    {
        $user = new User;

        $this->assertSame(1, $user->session_version);
    }

    public function test_deactivation_increments_session_version(): void
    {
        $actor =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                ]);

        $target =
            User::factory()
                ->create([
                    'is_active' => true,
                    'session_version' => 7,
                ]);

        $action = new DeactivateUser;

        $action->handle($actor, $target);

        $target->refresh();

        $this->assertFalse($target->is_active);
        $this->assertSame(8, $target->session_version);
    }

    public function test_session_version_changes_only_during_active_to_inactive_transitions(): void
    {
        $actor =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                ]);

        $target =
            User::factory()
                ->create([
                    'is_active' => true,
                    'session_version' => 7,
                ]);

        $deactivate = new DeactivateUser;
        $reactivate = new ReactivateUser;

        $deactivate->handle($actor, $target);

        $target->refresh();

        $this->assertFalse($target->is_active);
        $this->assertSame(8, $target->session_version);

        $deactivate->handle($actor, $target);

        $target->refresh();

        $this->assertFalse($target->is_active);
        $this->assertSame(8, $target->session_version);

        $reactivate->handle($actor, $target);

        $target->refresh();

        $this->assertTrue($target->is_active);
        $this->assertSame(8, $target->session_version);

        $deactivate->handle($actor, $target);

        $target->refresh();

        $this->assertFalse($target->is_active);
        $this->assertSame(9, $target->session_version);
    }

    #[DataProvider('staleTargetStateProvider')]
    public function test_deactivation_uses_current_persisted_session_version_and_account_state(
        bool $initialActive,
        bool $persistedActive,
        int $expectedVersion,
    ): void {
        $actor =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                ]);

        $target =
            User::factory()
                ->create([
                    'is_active' => $initialActive,
                    'session_version' => 7,
                ]);

        User::query()
            ->whereKey($target->id)
            ->update([
                'is_active' => $persistedActive,
                'session_version' => 8,
            ]);

        $action = new DeactivateUser;

        $action->handle($actor, $target);

        $target->refresh();

        $this->assertFalse($target->is_active);
        $this->assertSame(
            $expectedVersion,
            $target->session_version,
        );
    }

    /**
     * @return array<string, array{bool, bool, int}>
     */
    public static function staleTargetStateProvider(): array
    {
        return [
            'currently inactive' => [
                true,
                false,
                8,
            ],
            'currently active' => [
                false,
                true,
                9,
            ],
        ];
    }

    public function test_rejected_administrator_deactivation_preserves_session_version(): void
    {
        $actor =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'session_version' => 7,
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

        $actor->refresh();

        $this->assertTrue($actor->is_active);
        $this->assertSame(7, $actor->session_version);
    }

    public function test_unauthorized_deactivation_preserves_session_version(): void
    {
        $actor =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                ]);

        User::factory()
            ->create([
                'role' => UserRole::Admin,
            ]);

        $target =
            User::factory()
                ->create([
                    'is_active' => true,
                    'session_version' => 7,
                ]);

        User::query()
            ->whereKey($actor->id)
            ->update([
                'role' => UserRole::Operator->value,
            ]);

        $action = new DeactivateUser;

        try {
            $action->handle($actor, $target);

            $this->fail('AuthorizationException expected.');
        } catch (AuthorizationException) {
            // Expected exception.
        }

        $target->refresh();

        $this->assertTrue($target->is_active);
        $this->assertSame(7, $target->session_version);
    }

    public function test_deactivation_and_session_version_increment_are_rolled_back_together(): void
    {
        $actor =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                ]);

        $target =
            User::factory()
                ->create([
                    'is_active' => true,
                    'session_version' => 7,
                ]);

        $failure = new RuntimeException(
            'Simulated deactivation persistence failure.',
        );

        User::updated(function (User $updatedUser) use (
            $target,
            $failure,
        ): void {
            if (! $updatedUser->is($target)) {
                return;
            }

            $this->assertDatabaseHas('users', [
                'id' => $target->id,
                'is_active' => false,
                'session_version' => 8,
            ]);

            throw $failure;
        });

        $action = new DeactivateUser;

        try {
            $action->handle($actor, $target);

            $this->fail('RuntimeException expected.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $target->refresh();

        $this->assertTrue($target->is_active);
        $this->assertSame(7, $target->session_version);
    }

    public function test_role_change_preserves_session_version(): void
    {
        $actor =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                ]);

        $target =
            User::factory()
                ->create([
                    'role' => UserRole::Operator,
                    'session_version' => 7,
                ]);

        $action = new ChangeUserRole;

        $action->handle(
            $actor,
            $target,
            UserRole::Manager,
        );

        $target->refresh();

        $this->assertSame(
            UserRole::Manager,
            $target->role,
        );

        $this->assertSame(7, $target->session_version);
    }
}
