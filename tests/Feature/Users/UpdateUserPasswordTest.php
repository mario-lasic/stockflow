<?php

namespace Tests\Feature\Users;

use App\Actions\Users\UpdateUserPassword;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class UpdateUserPasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_user_can_update_own_password(): void
    {
        $currentPassword = 'CurrentPassword123!';
        $newPassword = 'NewSecurePassword456!';

        $user =
            User::factory()
                ->create([
                    'name' => 'Warehouse Employee',
                    'email' => 'employee@example.com',
                    'password' => Hash::make($currentPassword),
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now()->subDays(7),
                ]);

        $originalEmail = $user->email;
        $originalName = $user->name;
        $originalPasswordHash = $user->password;
        $originalVerifiedAt = $user->email_verified_at;

        $action = new UpdateUserPassword;

        $updatedUser = $action->handle($user, $currentPassword, $newPassword, $newPassword);
        $this->assertSame($user->id, $updatedUser->id);
        $user->refresh();
        $this->assertNotSame($originalPasswordHash, $user->password);
        $this->assertTrue(Hash::check($newPassword, $user->password));
        $this->assertFalse(Hash::check($currentPassword, $user->password));
        $this->assertNotSame($newPassword, $user->password);
        $this->assertSame($originalEmail, $user->email);
        $this->assertSame($originalName, $user->name);
        $this->assertSame(UserRole::Operator, $user->role);
        $this->assertTrue($user->is_active);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);
    }

    public function test_current_password_is_required_to_update_password(): void
    {
        $currentPassword = 'CurrentPassword123!';
        $newPassword = 'NewSecurePassword456!';

        $user =
            User::factory()
                ->create([
                    'password' => Hash::make($currentPassword),
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $originalPasswordHash = $user->password;

        $action = new UpdateUserPassword;

        try {
            $action->handle($user, '', $newPassword, $newPassword);

            $this->fail('Validation exception should have been thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('current_password', $exception->errors());
        }
        $user->refresh();
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertTrue(Hash::check($currentPassword, $user->password));
    }

    public function test_user_cannot_update_password_with_incorrect_current_password(): void
    {
        $currentPassword = 'CurrentPassword123!';
        $incorrectPassword = 'IncorrectPassword456!';
        $newPassword = 'NewSecurePassword789!';

        $user =
            User::factory()
                ->create([
                    'password' => Hash::make($currentPassword),
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $originalPasswordHash = $user->password;

        $action = new UpdateUserPassword;

        try {
            $action->handle($user, $incorrectPassword, $newPassword, $newPassword);

            $this->fail('Validation exception should have been thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('current_password', $exception->errors());
        }
        $user->refresh();
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertTrue(Hash::check($currentPassword, $user->password));
    }

    #[DataProvider('invalidPasswords')]
    public function test_user_cannot_update_password_with_invalid_new_password(
        string $newPassword,
    ): void {
        $currentPassword = 'CurrentPassword123!';

        $user =
            User::factory()
                ->create([
                    'password' => Hash::make($currentPassword),
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $originalPasswordHash = $user->password;

        $action = new UpdateUserPassword;

        try {
            $action->handle($user, $currentPassword, $newPassword, $newPassword);

            $this->fail('Validation exception should have been thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('password', $exception->errors());
        }
        $user->refresh();
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertTrue(Hash::check($currentPassword, $user->password));
    }

    public static function invalidPasswords(): array
    {
        return [
            'empty password' => [''],
            'password below minimum length' => ['abc'],
        ];
    }

    public function test_user_cannot_update_password_when_confirmation_does_not_match(): void
    {
        $currentPassword = 'CurrentPassword123!';
        $newPassword = 'NewSecurePassword456!';
        $passwordConfirmation = 'DifferentPassword789!';

        $user =
            User::factory()
                ->create([
                    'password' => Hash::make($currentPassword),
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $originalPasswordHash = $user->password;

        $action = new UpdateUserPassword;

        try {
            $action->handle($user, $currentPassword, $newPassword, $passwordConfirmation);

            $this->fail('Validation exception should have been thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('password', $exception->errors());
        }
        $user->refresh();
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertTrue(Hash::check($currentPassword, $user->password));
    }

    public function test_unverified_user_cannot_update_password(): void
    {
        $currentPassword = 'CurrentPassword123!';
        $newPassword = 'NewSecurePassword456!';

        $user = User::factory()
            ->unverified()
            ->create([
                'password' => Hash::make($currentPassword),
                'role' => UserRole::Operator,
                'is_active' => true,
            ]);

        $originalPasswordHash = $user->password;

        $action = new UpdateUserPassword;

        try {
            $action->handle($user, $currentPassword, $newPassword, $newPassword);

            $this->fail('Authorization exception should have been thrown.');
        } catch (AuthorizationException) {
            // AuthorizationException
        }
        $user->refresh();
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertTrue(Hash::check($currentPassword, $user->password));
        $this->assertNull($user->email_verified_at);
    }

    public function test_password_reset_token_is_invalidated_after_password_update(): void
    {
        $currentPassword = 'CurrentPassword123!';
        $newPassword = 'NewSecurePassword456!';

        $user =
            User::factory()
                ->create([
                    'password' => Hash::make($currentPassword),
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $broker = Password::broker();
        $token = $broker->createToken($user);

        $action = new UpdateUserPassword;

        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);
        $action->handle($user, $currentPassword, $newPassword, $newPassword);
        $user->refresh();
        $this->assertFalse($broker->tokenExists($user, $token));
        $this->assertDatabaseMissing('password_reset_tokens', [
            'email' => $user->email,
        ]);
        $this->assertTrue(Hash::check($newPassword, $user->password));
    }

    #[DataProvider('invalidPasswordUpdateData')]
    public function test_failed_password_update_preserves_reset_token(
        string $submittedCurrentPassword,
        string $newPassword,
        string $passwordConfirmation,
        string $expectedErrorField,
    ): void {
        $currentPassword = 'CurrentPassword123!';

        $user =
            User::factory()
                ->create([
                    'password' => Hash::make($currentPassword),
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $originalPasswordHash = $user->password;

        $broker = Password::broker();
        $token = $broker->createToken($user);

        $action = new UpdateUserPassword;

        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);
        try {
            $action->handle($user, $submittedCurrentPassword, $newPassword, $passwordConfirmation);
            $this->fail('Validation exception should have been thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($expectedErrorField, $exception->errors());
        }
        $user->refresh();
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertTrue(Hash::check($currentPassword, $user->password));
        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);
    }

    public static function invalidPasswordUpdateData(): array
    {
        return [
            'missing current password' => [
                '',
                'NewSecurePassword456!',
                'NewSecurePassword456!',
                'current_password',
            ],
            'incorrect current password' => [
                'IncorrectPassword123!',
                'NewSecurePassword456!',
                'NewSecurePassword456!',
                'current_password',
            ],
            'invalid new password' => [
                'CurrentPassword123!',
                'abc',
                'abc',
                'password',
            ],
            'password confirmation mismatch' => [
                'CurrentPassword123!',
                'NewSecurePassword456!',
                'DifferentPassword789!',
                'password',
            ],
        ];
    }

    public function test_password_update_is_rolled_back_when_token_invalidation_fails(): void
    {
        $currentPassword = 'CurrentPassword123!';
        $newPassword = 'NewSecurePassword456!';

        $user = User::factory()->create([
            'password' => Hash::make($currentPassword),
            'role' => UserRole::Operator,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $originalPasswordHash = $user->password;

        $broker = Password::broker();
        $token = $broker->createToken($user);

        $failure = new RuntimeException(
            'Simulated failure during password reset token invalidation.'
        );

        $action = new UpdateUserPassword;

        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);

        $failingBroker = Mockery::mock(PasswordBroker::class);

        $failingBroker->shouldReceive('deleteToken')
            ->once()
            ->andReturnUsing(function (User $target) use (
                $broker,
                $newPassword,
                $failure,
            ): void {
                $this->assertTrue(
                    Hash::check($newPassword, $target->fresh()->password)
                );

                $broker->deleteToken($target);

                $this->assertDatabaseMissing('password_reset_tokens', [
                    'email' => $target->email,
                ]);

                throw $failure;
            });

        Password::shouldReceive('broker')
            ->once()
            ->andReturn($failingBroker);

        try {
            $action->handle($user, $currentPassword, $newPassword, $newPassword);

            $this->fail('Runtime exception should have been thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
        $user->refresh();
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertTrue(Hash::check($currentPassword, $user->password));
        $this->assertFalse(Hash::check($newPassword, $user->password));
        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);
    }

    public function test_password_update_fails_when_model_persistence_is_cancelled(): void
    {
        $currentPassword = 'CurrentPassword123!';
        $newPassword = 'NewSecurePassword456!';

        $user = User::factory()->create([
            'password' => Hash::make($currentPassword),
            'role' => UserRole::Operator,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $originalPasswordHash = $user->password;

        $broker = Password::broker();
        $token = $broker->createToken($user);

        $action = new UpdateUserPassword;

        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);

        User::saving(static function (User $model): bool {
            return false;
        });

        $exceptionThrown = false;
        try {
            $action->handle($user, $currentPassword, $newPassword, $newPassword);
        } catch (RuntimeException $exception) {
            $this->assertSame('Failed to persist user password.', $exception->getMessage());
            $exceptionThrown = true;
        }
        $this->assertTrue($exceptionThrown, 'RuntimeException was not thrown');
        $user->refresh();
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertTrue(Hash::check($currentPassword, $user->password));
        $this->assertFalse(Hash::check($newPassword, $user->password));
        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);
    }
}
