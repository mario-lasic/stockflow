<?php

namespace App\Actions\Users;

use App\Models\User;
use App\Support\AdministratorContinuityGuard;
use App\Support\EmailNormalizer;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class UpdateUserProfile
{
    public function handle(
        User $actor,
        string $name,
        string $email,
        ?string $currentPassword = null,
    ): User {
        DB::transaction(function () use ($actor, $name, $email, $currentPassword) {
            AdministratorContinuityLock::acquire();
            $actor->refresh();

            if (! $actor->hasVerifiedEmail() || ! $actor->is_active) {
                throw new AuthorizationException;
            }

            Validator::make(['name' => $name], ['name' => ['required', 'string', 'max:255']])
                ->validate();

            $normalizedEmail = EmailNormalizer::normalize($email);

            $emailChanged = $normalizedEmail !== $actor->email;

            if ($emailChanged) {
                $this->validateCurrentPassword($actor, $currentPassword);
                $this->validateEmail($actor, $normalizedEmail);
                AdministratorContinuityGuard::ensureCanRemove($actor);
                Password::broker()
                    ->deleteToken($actor);
                $actor->email_verified_at = null;
            }

            $actor->name = $name;
            $actor->email = $normalizedEmail;

            if (! $actor->save()) {
                throw new RuntimeException('Failed to persist user profile.');
            }
        });

        return $actor;
    }

    private function validateCurrentPassword(
        User $actor,
        ?string $currentPassword,
    ): void {
        Validator::make(['current_password' => $currentPassword], ['current_password' => ['required', 'string']])
            ->validate();
        if (! Hash::check($currentPassword, $actor->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'The current password is incorrect.',
            ]);
        }
    }

    private function validateEmail(
        User $actor,
        string $email,
    ): void {
        Validator::make(['email' => $email],
            [
                'email' => [
                    'required',
                    'string',
                    'email',
                    Rule::unique('users', 'email')
                        ->ignore($actor),
                    'max:255',
                ],
            ])
            ->validate();
    }
}
