<?php

namespace Tests\Feature\Users;

use App\Actions\Users\UpdateUserProfile;
use App\Enums\UserRole;
use App\Exceptions\Users\LastEligibleAdministratorException;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdministratorEmailChangeTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('replacementAdministratorProvider')]
    public function test_last_eligible_administrator_cannot_change_email(
        ?bool $replacementActive,
        ?bool $replacementVerified,
    ): void {
        $actor =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'admin@example.com',
                    'role' => UserRole::Admin,
                ]);

        if ($replacementActive !== null) {
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => $replacementActive,
                    'email_verified_at' => $replacementVerified
                        ? now()
                        : null,
                ]);
        }

        $originalVerifiedAt = $actor->email_verified_at;
        $originalPasswordHash = $actor->password;

        $broker = Password::broker();
        $token = $broker->createToken($actor);

        $action = new UpdateUserProfile;

        try {
            $action->handle(
                $actor,
                'Updated Name',
                'updated@example.com',
                'password',
            );

            $this->fail(
                'LastEligibleAdministratorException expected.',
            );
        } catch (LastEligibleAdministratorException) {
            // Expected exception.
        }

        $actor->refresh();

        $this->assertSame('Original Name', $actor->name);
        $this->assertSame('admin@example.com', $actor->email);
        $this->assertEquals(
            $originalVerifiedAt,
            $actor->email_verified_at,
        );
        $this->assertSame(
            $originalPasswordHash,
            $actor->password,
        );
        $this->assertTrue($actor->isEligibleAdministrator());
        $this->assertTrue($broker->tokenExists($actor, $token));
    }

    /**
     * @return array<string, array{?bool, ?bool}>
     */
    public static function replacementAdministratorProvider(): array
    {
        return [
            'no replacement' => [null, null],
            'inactive replacement' => [false, true],
            'unverified replacement' => [true, false],
        ];
    }

    public function test_administrator_can_change_email_when_another_eligible_administrator_exists(): void
    {
        $actor =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'email' => 'admin@example.com',
                ]);

        $remainingAdministrator =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                ]);

        $originalPasswordHash = $actor->password;

        Password::broker()
            ->createToken($actor);

        $action = new UpdateUserProfile;

        $updatedUser = $action->handle(
            $actor,
            'Updated Name',
            ' Updated@Example.com ',
            'password',
        );

        $this->assertSame($actor->id, $updatedUser->id);

        $actor->refresh();

        $this->assertSame('Updated Name', $actor->name);
        $this->assertSame('updated@example.com', $actor->email);
        $this->assertNull($actor->email_verified_at);
        $this->assertTrue($actor->is_active);
        $this->assertSame(UserRole::Admin, $actor->role);
        $this->assertSame(
            $originalPasswordHash,
            $actor->password,
        );
        $this->assertFalse($actor->isEligibleAdministrator());
        $this->assertTrue(
            $remainingAdministrator->refresh()
                ->isEligibleAdministrator(),
        );
        $this->assertDatabaseMissing('password_reset_tokens', [
            'email' => 'admin@example.com',
        ]);
    }

    public function test_last_eligible_administrator_can_update_name_with_equivalent_email(): void
    {
        $actor =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'admin@example.com',
                    'role' => UserRole::Admin,
                ]);

        $originalVerifiedAt = $actor->email_verified_at;

        $broker = Password::broker();
        $token = $broker->createToken($actor);

        $action = new UpdateUserProfile;

        $action->handle(
            $actor,
            'Updated Name',
            ' Admin@Example.com ',
        );

        $actor->refresh();

        $this->assertSame('Updated Name', $actor->name);
        $this->assertSame('admin@example.com', $actor->email);
        $this->assertEquals(
            $originalVerifiedAt,
            $actor->email_verified_at,
        );
        $this->assertTrue($actor->isEligibleAdministrator());
        $this->assertTrue($broker->tokenExists($actor, $token));
    }

    public function test_email_change_uses_current_administrator_role(): void
    {
        $actor =
            User::factory()
                ->create([
                    'email' => 'operator@example.com',
                    'role' => UserRole::Operator,
                ]);

        User::query()
            ->whereKey($actor->id)
            ->update([
                'role' => UserRole::Admin->value,
            ]);

        $action = new UpdateUserProfile;

        try {
            $action->handle(
                $actor,
                $actor->name,
                'updated@example.com',
                'password',
            );

            $this->fail(
                'LastEligibleAdministratorException expected.',
            );
        } catch (LastEligibleAdministratorException) {
            // Expected exception.
        }

        $this->assertTrue(
            $actor->refresh()
                ->isEligibleAdministrator(),
        );
        $this->assertSame('operator@example.com', $actor->email);
    }

    #[DataProvider('revokedEligibilityProvider')]
    public function test_actor_who_has_lost_account_eligibility_cannot_update_profile(
        array $changes,
    ): void {
        $actor =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'admin@example.com',
                    'role' => UserRole::Admin,
                ]);

        User::factory()
            ->create([
                'role' => UserRole::Admin,
            ]);

        User::query()
            ->whereKey($actor->id)
            ->update($changes);

        $action = new UpdateUserProfile;

        try {
            $action->handle(
                $actor,
                'Updated Name',
                'admin@example.com',
            );

            $this->fail('AuthorizationException expected.');
        } catch (AuthorizationException) {
            // Expected exception.
        }

        $this->assertSame(
            'Original Name',
            $actor->refresh()->name,
        );
        $this->assertSame('admin@example.com', $actor->email);
        $this->assertFalse($actor->isEligibleAdministrator());
    }

    /**
     * @return array<string, array{array<string, bool|null>}>
     */
    public static function revokedEligibilityProvider(): array
    {
        return [
            'deactivated' => [
                ['is_active' => false],
            ],
            'unverified email' => [
                ['email_verified_at' => null],
            ],
        ];
    }

    public function test_email_comparison_uses_current_persisted_email(): void
    {
        $actor =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'old@example.com',
                    'role' => UserRole::Admin,
                ]);

        User::factory()
            ->create([
                'role' => UserRole::Admin,
            ]);

        User::query()
            ->whereKey($actor->id)
            ->update([
                'email' => 'current@example.com',
            ]);

        $action = new UpdateUserProfile;

        try {
            $action->handle(
                $actor,
                'Updated Name',
                'old@example.com',
            );

            $this->fail('ValidationException expected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'current_password',
                $exception->errors(),
            );
        }

        $actor->refresh();

        $this->assertSame('Original Name', $actor->name);
        $this->assertSame('current@example.com', $actor->email);
        $this->assertTrue($actor->isEligibleAdministrator());
    }

    #[DataProvider('invalidEmailChangeProvider')]
    public function test_profile_validation_precedes_administrator_continuity_check(
        string $email,
        ?string $currentPassword,
        string $expectedErrorField,
    ): void {
        $actor =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'admin@example.com',
                    'role' => UserRole::Admin,
                ]);

        User::factory()
            ->create([
                'email' => 'taken@example.com',
                'role' => UserRole::Operator,
            ]);

        $originalVerifiedAt = $actor->email_verified_at;

        $action = new UpdateUserProfile;

        try {
            $action->handle(
                $actor,
                'Updated Name',
                $email,
                $currentPassword,
            );

            $this->fail('ValidationException expected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                $expectedErrorField,
                $exception->errors(),
            );
        }

        $actor->refresh();

        $this->assertSame('Original Name', $actor->name);
        $this->assertSame('admin@example.com', $actor->email);
        $this->assertEquals(
            $originalVerifiedAt,
            $actor->email_verified_at,
        );
        $this->assertTrue($actor->isEligibleAdministrator());
    }

    /**
     * @return array<string, array{string, ?string, string}>
     */
    public static function invalidEmailChangeProvider(): array
    {
        return [
            'missing password' => [
                'updated@example.com',
                null,
                'current_password',
            ],
            'incorrect password' => [
                'updated@example.com',
                'incorrect-password',
                'current_password',
            ],
            'duplicate email' => [
                'taken@example.com',
                'password',
                'email',
            ],
        ];
    }
}
