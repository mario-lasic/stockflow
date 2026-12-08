<?php

namespace Tests\Feature\Users;

use App\Actions\Users\UpdateUserProfile;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class UpdateUserProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_update_name_without_current_password(): void
    {
        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $originalVerifiedAt = $user->email_verified_at;
        $originalPasswordHash = $user->password;
        $originalEmail = $user->email;

        $newName = 'Updated Name';

        $action = new UpdateUserProfile;

        $updatedUser = $action->handle($user, $newName, $user->email, null);
        $this->assertSame($newName, $updatedUser->name);
        $this->assertSame($user->id, $updatedUser->id);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => $newName,
            'email' => $originalEmail,
        ]);
        $user->refresh();
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);
        $this->assertSame(UserRole::Operator, $user->role);
        $this->assertSame($originalEmail, $user->email);
        $this->assertTrue($user->is_active);
    }

    public function test_user_can_update_email_with_correct_password(): void
    {
        $currentPassword = 'SecurePassword123!';

        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'password' => Hash::make($currentPassword),
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $originalPasswordHash = $user->password;
        $originalName = $user->name;
        $originalEmail = $user->email;

        $newEmail = 'updated@example.com';

        $action = new UpdateUserProfile;

        $updatedUser = $action->handle($user, $user->name, $newEmail, $currentPassword);
        $this->assertSame($user->id, $updatedUser->id);
        $this->assertSame($newEmail, $updatedUser->email);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => $originalName,
            'email' => $newEmail,
        ]);
        $user->refresh();
        $this->assertNotSame($originalEmail, $user->email);
        $this->assertNull($user->email_verified_at);
        $this->assertSame($originalName, $user->name);
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertSame(UserRole::Operator, $user->role);
        $this->assertTrue($user->is_active);
    }

    public function test_user_cannot_update_email_without_current_password(): void
    {
        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $originalName = $user->name;
        $originalEmail = $user->email;
        $originalVerifiedAt = $user->email_verified_at;
        $originalPasswordHash = $user->password;

        $newName = 'Updated Name';
        $newEmail = 'updated@example.com';

        $action = new UpdateUserProfile;

        try {
            $action->handle($user, $newName, $newEmail, null);

            $this->fail('ValidationException was not thrown');
        } catch (ValidationException $exception) {
            // ValidationException
            $this->assertArrayHasKey('current_password', $exception->errors());
        }
        $user->refresh();
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertEquals($originalName, $user->name);
        $this->assertSame($originalEmail, $user->email);
        $this->assertTrue($user->is_active);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);
        $this->assertSame(UserRole::Operator, $user->role);
    }

    public function test_user_cannot_update_email_with_incorrect_password(): void
    {
        $currentPassword = 'SecurePassword123!';
        $incorrectPassword = 'IncorrectPassword456!';

        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'password' => Hash::make($currentPassword),
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $originalName = $user->name;
        $originalEmail = $user->email;
        $originalVerifiedAt = $user->email_verified_at;
        $originalPasswordHash = $user->password;

        $newName = 'Updated Name';
        $newEmail = 'updated@example.com';

        $action = new UpdateUserProfile;

        try {
            $action->handle($user, $newName, $newEmail, $incorrectPassword);

            $this->fail('ValidationException was not thrown');
        } catch (ValidationException $exception) {
            // ValidationException
            $this->assertArrayHasKey('current_password', $exception->errors());
        }
        $user->refresh();
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertEquals($originalName, $user->name);
        $this->assertSame($originalEmail, $user->email);
        $this->assertTrue($user->is_active);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);
        $this->assertSame(UserRole::Operator, $user->role);
    }

    public function test_updated_email_is_normalized_before_persistence(): void
    {
        $currentPassword = 'SecurePassword123!';

        $user =
            User::factory()
                ->create([
                    'email' => 'operator@example.com',
                    'password' => Hash::make($currentPassword),
                    'email_verified_at' => now(),
                ]);

        $newEmail = ' Updated@Example.com ';
        $expectedEmail = 'updated@example.com';

        $action = new UpdateUserProfile;

        $updatedUser = $action->handle($user, $user->name, $newEmail, $currentPassword);
        $this->assertSame($user->id, $updatedUser->id);
        $this->assertSame($expectedEmail, $updatedUser->email);
        $user->refresh();
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'email' => $expectedEmail,
        ]);
        $this->assertDatabaseMissing('users', [
            'id' => $user->id,
            'email' => $newEmail,
        ]);
        $this->assertNull($user->email_verified_at);
    }

    public function test_equivalent_email_does_not_require_password_or_reverification(): void
    {
        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'email_verified_at' => now()->subDays(7),
                ]);

        $originalEmail = $user->email;
        $originalVerifiedAt = $user->email_verified_at;
        $originalPasswordHash = $user->password;

        $newName = 'Updated Name';
        $submittedEmail = ' Operator@Example.com ';

        $action = new UpdateUserProfile;

        $updatedUser = $action->handle($user, $newName, $submittedEmail, null);
        $this->assertSame($user->id, $updatedUser->id);
        $user->refresh();
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => $newName,
            'email' => $originalEmail,
        ]);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);
        $this->assertSame($originalPasswordHash, $user->password);
    }

    public function test_user_cannot_update_email_to_an_existing_email_address(): void
    {
        $currentPassword = 'SecurePassword123!';

        $existingUser =
            User::factory()
                ->create([
                    'email' => 'taken@example.com',
                ]);

        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'password' => Hash::make($currentPassword),
                    'email_verified_at' => now(),
                ]);

        $originalName = $user->name;
        $originalEmail = $user->email;
        $originalVerifiedAt = $user->email_verified_at;
        $originalPasswordHash = $user->password;

        $newName = 'Updated Name';
        $newEmail = ' Taken@Example.com ';

        $action = new UpdateUserProfile;

        try {
            $action->handle($user, $newName, $newEmail, $currentPassword);

            $this->fail('ValidationException was not thrown');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }

        $user->refresh();
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertSame($originalName, $user->name);
        $this->assertSame($originalEmail, $user->email);
        $this->assertTrue($user->is_active);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => $originalName,
            'email' => $originalEmail,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $existingUser->id,
            'email' => $existingUser->email,
        ]);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_unverified_user_cannot_update_profile(): void
    {
        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => null,
                ]);

        $originalName = $user->name;
        $originalEmail = $user->email;
        $originalPasswordHash = $user->password;

        $newName = 'Updated Name';

        $action = new UpdateUserProfile;

        try {
            $action->handle($user, $newName, $originalEmail, null);

            $this->fail('AuthorizationException was not thrown');
        } catch (AuthorizationException) {
            // AuthorizationException
        }
        $user->refresh();
        $this->assertSame($originalName, $user->name);
        $this->assertSame($originalEmail, $user->email);
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertNull($user->email_verified_at);
        $this->assertTrue($user->is_active);
        $this->assertSame(UserRole::Operator, $user->role);
    }

    public function test_user_cannot_update_profile_with_empty_name(): void
    {
        $currentPassword = 'SecurePassword123!';

        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'password' => Hash::make($currentPassword),
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now()->subDays(7),
                ]);

        $originalName = $user->name;
        $originalEmail = $user->email;
        $originalVerifiedAt = $user->email_verified_at;
        $originalPasswordHash = $user->password;

        $newName = '';
        $newEmail = 'updated@example.com';

        $action = new UpdateUserProfile;

        try {
            $action->handle($user, $newName, $newEmail, $currentPassword);

            $this->fail('ValidationException was not thrown');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('name', $exception->errors());
        }
        $user->refresh();
        $this->assertSame($originalName, $user->name);
        $this->assertSame($originalEmail, $user->email);
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);
        $this->assertSame(UserRole::Operator, $user->role);
        $this->assertTrue($user->is_active);
    }

    #[DataProvider('invalidProfileData')]
    public function test_user_cannot_update_profile_with_invalid_data(
        string $name,
        string $email,
        string $expectedErrorField,
    ): void {
        $currentPassword = 'SecurePassword123!';

        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'password' => Hash::make($currentPassword),
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now()->subDays(7),
                ]);

        $originalName = $user->name;
        $originalEmail = $user->email;
        $originalVerifiedAt = $user->email_verified_at;
        $originalPasswordHash = $user->password;

        $action = new UpdateUserProfile;

        try {
            $action->handle($user, $name, $email, $currentPassword);

            $this->fail('ValidationException was not thrown');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($expectedErrorField, $exception->errors());
        }
        $user->refresh();
        $this->assertSame($originalName, $user->name);
        $this->assertSame($originalEmail, $user->email);
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);
        $this->assertSame(UserRole::Operator, $user->role);
        $this->assertTrue($user->is_active);
    }

    public static function invalidProfileData(): array
    {
        return [
            'empty name without email change' => [
                '',
                'operator@example.com',
                'name',
            ],
            'name exceeds maximum length' => [
                str_repeat('a', 256),
                'operator@example.com',
                'name',
            ],
            'invalid email format' => [
                'Updated Name',
                'invalid-email',
                'email',
            ],
            'empty email' => [
                'Updated Name',
                '',
                'email',
            ],
            'email exceeds maximum length' => [
                'Updated Name',
                str_repeat('a', 64).'@'.str_repeat('b', 63).'.'
                .str_repeat('c', 63).'.'.str_repeat('d', 63).'.com',
                'email',
            ],
        ];
    }

    public function test_password_is_validated_before_email_uniqueness(): void
    {
        $currentPassword = 'SecurePassword123!';
        $incorrectPassword = 'IncorrectPassword456!';

        User::factory()
            ->create([
                'email' => 'taken@example.com',
            ]);

        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'password' => Hash::make($currentPassword),
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now()->subDays(7),
                ]);

        $originalName = $user->name;
        $originalEmail = $user->email;
        $originalVerifiedAt = $user->email_verified_at;
        $originalPasswordHash = $user->password;

        $newName = 'Updated Name';
        $newEmail = 'taken@example.com';

        $action = new UpdateUserProfile;

        try {
            $action->handle($user, $newName, $newEmail, $incorrectPassword);

            $this->fail('ValidationException was not thrown');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('current_password', $exception->errors());
            $this->assertArrayNotHasKey('email', $exception->errors());
        }
        $user->refresh();
        $this->assertSame($originalName, $user->name);
        $this->assertSame($originalEmail, $user->email);
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);
        $this->assertSame(UserRole::Operator, $user->role);
        $this->assertTrue($user->is_active);
    }

    public function test_password_reset_token_is_invalidated_after_email_change(): void
    {
        $currentPassword = 'SecurePassword123!';

        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'password' => Hash::make($currentPassword),
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $originalEmail = $user->email;
        $newEmail = 'updated@example.com';

        $broker = Password::broker();
        $token = $broker->createToken($user);

        $action = new UpdateUserProfile;

        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $originalEmail,
        ]);
        $action->handle($user, $user->name, $newEmail, $currentPassword);
        $user->refresh();
        $this->assertSame($newEmail, $user->email);
        $this->assertNull($user->email_verified_at);
        $this->assertDatabaseMissing('password_reset_tokens', [
            'email' => $originalEmail,
        ]);
    }

    public function test_password_reset_token_is_preserved_after_name_change(): void
    {
        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now()->subDays(7),
                ]);

        $originalEmail = $user->email;
        $originalVerifiedAt = $user->email_verified_at;

        $newName = 'Updated Name';

        $broker = Password::broker();
        $token = $broker->createToken($user);

        $action = new UpdateUserProfile;

        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $originalEmail,
        ]);
        $action->handle($user, $newName, $originalEmail, null);
        $user->refresh();
        $this->assertSame($newName, $user->name);
        $this->assertSame($originalEmail, $user->email);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $originalEmail,
        ]);
        $this->assertTrue($broker->tokenExists($user, $token));
    }

    public function test_password_reset_token_is_preserved_when_email_is_equivalent(): void
    {
        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now()->subDays(7),
                ]);

        $originalEmail = $user->email;
        $originalVerifiedAt = $user->email_verified_at;

        $newName = 'Updated Name';
        $submittedEmail = ' Operator@Example.com ';

        $broker = Password::broker();
        $token = $broker->createToken($user);

        $action = new UpdateUserProfile;

        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $originalEmail,
        ]);
        $action->handle($user, $newName, $submittedEmail, null);
        $user->refresh();
        $this->assertSame($newName, $user->name);
        $this->assertSame($originalEmail, $user->email);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $originalEmail,
        ]);
        $this->assertTrue($broker->tokenExists($user, $token));
    }

    #[DataProvider('failedEmailChangeData')]
    public function test_password_reset_token_is_preserved_after_failed_email_change(
        string $email,
        ?string $currentPassword,
        string $expectedErrorField,
    ): void {
        User::factory()
            ->create([
                'email' => 'taken@example.com',
            ]);

        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'password' => Hash::make('SecurePassword123!'),
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now()->subDays(7),
                ]);

        $originalName = $user->name;
        $originalEmail = $user->email;
        $originalVerifiedAt = $user->email_verified_at;

        $newName = 'Updated Name';

        $broker = Password::broker();
        $token = $broker->createToken($user);

        $action = new UpdateUserProfile;

        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);
        try {
            $action->handle($user, $newName, $email, $currentPassword);

            $this->fail('ValidationException was not thrown');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($expectedErrorField, $exception->errors());
        }
        $user->refresh();
        $this->assertSame($originalName, $user->name);
        $this->assertSame($originalEmail, $user->email);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);
        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);
    }

    public static function failedEmailChangeData(): array
    {
        return [
            'missing password' => [
                'updated@example.com',
                null,
                'current_password',
            ],
            'incorrect password' => [
                'updated@example.com',
                'IncorrectPassword456!',
                'current_password',
            ],
            'duplicate email' => [
                'taken@example.com',
                'SecurePassword123!',
                'email',
            ],
        ];
    }

    public function test_profile_update_and_token_deletion_are_rolled_back_on_failure(): void
    {
        $currentPassword = 'SecurePassword123!';

        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'password' => Hash::make($currentPassword),
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now()->subDays(7),
                ]);

        $originalName = $user->name;
        $originalEmail = $user->email;
        $originalVerifiedAt = $user->email_verified_at;
        $originalPasswordHash = $user->password;

        $newName = 'Updated Name';
        $newEmail = 'updated@example.com';

        $broker = Password::broker();
        $token = $broker->createToken($user);

        $failure = new RuntimeException('Simulated profile persistence failure');

        $action = new UpdateUserProfile;

        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);
        User::updated(function (User $updatedUser) use (
            $user,
            $originalEmail,
            $newEmail,
            $failure,
        ): void {
            if (! $updatedUser->is($user)) {
                return;
            }

            $this->assertDatabaseMissing('password_reset_tokens', [
                'email' => $originalEmail,
            ]);

            $this->assertDatabaseHas('users', [
                'id' => $user->id,
                'email' => $newEmail,
                'email_verified_at' => null,
            ]);

            throw $failure;
        });
        try {
            $action->handle($user, $newName, $newEmail, $currentPassword);
            $this->fail('RuntimeException was not thrown');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
        $user->refresh();
        $this->assertSame($originalName, $user->name);
        $this->assertSame($originalEmail, $user->email);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertSame(UserRole::Operator, $user->role);
        $this->assertTrue($user->is_active);
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);
    }

    public function test_profile_update_is_rolled_back_when_save_is_cancelled(): void
    {
        $currentPassword = 'SecurePassword123!';

        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'password' => Hash::make($currentPassword),
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now()->subDays(7),
                ]);

        $originalName = $user->name;
        $originalEmail = $user->email;
        $originalVerifiedAt = $user->email_verified_at;
        $originalPasswordHash = $user->password;

        $newName = 'Updated Name';
        $newEmail = 'updated@example.com';

        $broker = Password::broker();
        $token = $broker->createToken($user);

        $action = new UpdateUserProfile;

        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);

        User::saving(function (User $savingUser) use ($user): ?bool {
            if ($savingUser->is($user)) {
                return false;
            }

            return null;
        });
        $exceptionThrown = false;
        try {
            $action->handle($user, $newName, $newEmail, $currentPassword);
        } catch (RuntimeException $exception) {
            $this->assertSame('Failed to persist user profile.', $exception->getMessage());
            $exceptionThrown = true;
        }
        $this->assertTrue($exceptionThrown, 'RuntimeException was not thrown');
        $user->refresh();
        $this->assertSame($originalName, $user->name);
        $this->assertSame($originalEmail, $user->email);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertSame(UserRole::Operator, $user->role);
        $this->assertTrue($user->is_active);
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $originalEmail,
        ]);
        $this->assertTrue($broker->tokenExists($user, $token));
    }
}
