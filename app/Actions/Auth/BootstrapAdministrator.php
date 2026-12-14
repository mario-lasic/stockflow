<?php

namespace App\Actions\Auth;

use App\Enums\UserRole;
use App\Exceptions\Auth\BootstrapNotAllowedException;
use App\Models\User;
use App\Support\EmailNormalizer;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Support\Facades\DB;

class BootstrapAdministrator
{
    /**
     * @throws BootstrapNotAllowedException
     */
    public function handle(
        string $name,
        string $email,
        string $password,
    ): User {
        $email = EmailNormalizer::normalize($email);

        return DB::transaction(function () use ($name, $email, $password): User {
            AdministratorContinuityLock::acquire();
            if (User::exists()) {
                throw new BootstrapNotAllowedException('Bootstrap is not allowed when user accounts already exist.');
            }

            $user = new User;
            $user->name = $name;
            $user->email = $email;
            $user->password = $password;
            $user->role = UserRole::Admin;
            $user->is_active = true;
            $user->email_verified_at = now();
            $user->save();

            return $user;
        });
    }
}
