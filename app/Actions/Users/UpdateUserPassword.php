<?php

namespace App\Actions\Users;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class UpdateUserPassword
{
    use PasswordValidationRules;

    public function handle(
        User $actor,
        string $currentPassword,
        string $password,
        string $passwordConfirmation,
    ): User {
        if (! $actor->hasVerifiedEmail()) {
            throw new AuthorizationException;
        }

        $this->validateCurrentPassword($actor, $currentPassword);
        $this->validateNewPassword($password, $passwordConfirmation);

        DB::transaction(function () use ($actor, $password) {
            $actor->password = $password;
            if (! $actor->save()) {
                throw new RuntimeException('Failed to persist user password.');
            }
            Password::broker()
                ->deleteToken($actor);
        });

        return $actor;
    }

    private function validateCurrentPassword(
        User $actor,
        string $currentPassword,
    ): void {
        Validator::make(['current_password' => $currentPassword], ['current_password' => ['required', 'string']])
            ->validate();
        if (! Hash::check($currentPassword, $actor->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'The current password is incorrect.',
            ]);
        }
    }

    private function validateNewPassword(
        string $password,
        string $passwordConfirmation,
    ): void {
        Validator::make(['password' => $password, 'password_confirmation' => $passwordConfirmation],
            ['password' => $this->passwordRules()])
            ->validate();
    }
}
