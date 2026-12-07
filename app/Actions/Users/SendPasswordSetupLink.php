<?php

namespace App\Actions\Users;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Password;

class SendPasswordSetupLink
{
    public function handle(User $actor, User $user): string
    {
        Gate::forUser($actor)->authorize('create', User::class);

        return Password::sendResetLink([
            'email' => $user->email,
        ]);
    }
}
