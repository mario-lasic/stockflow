<?php

namespace App\Actions\Users;

use App\Models\User;
use App\Support\AdministratorContinuityGuard;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DeactivateUser
{
    public function handle(
        User $actor,
        User $target,
    ): void {
        DB::transaction(function () use ($actor, $target) {
            AdministratorContinuityLock::acquire();
            $actor->refresh();
            $target->refresh();
            Gate::forUser($actor)
                ->authorize('deactivate', User::class);

            if (! $target->is_active) {
                return;
            }

            AdministratorContinuityGuard::ensureCanRemove($target);

            $target->is_active = false;
            $target->session_version = $target->session_version + 1;
            $target->remember_token = null;
            $target->save();
        });
    }
}
