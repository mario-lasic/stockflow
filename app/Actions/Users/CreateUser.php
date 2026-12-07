<?php

namespace App\Actions\Users;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\EmailNormalizer;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CreateUser
{
    public function handle(
        User $actor,
        string $name,
        string $email,
        UserRole $role,
    ): User {
        Gate::forUser($actor)
            ->authorize('create', User::class);

        $email = EmailNormalizer::normalize($email);

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
        ], [
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email',
        ]);
        $validated = $validator->validated();

        $password = Str::random(64);

        $user = new User;
        $user->name = $validated['name'];
        $user->email = $validated['email'];
        $user->role = $role;
        $user->password = $password;
        $user->is_active = true;
        $user->email_verified_at = null;
        $user->save();

        return $user;
    }
}
