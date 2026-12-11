<?php

namespace App\Actions\Users;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\AdministratorContinuityGuard;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ChangeUserRole
{
    public function handle(
        User $actor,
        User $target,
        UserRole $role,
    ): void {
        DB::transaction(function () use ($actor, $target, $role) {
            AdministratorContinuityLock::acquire();
            $actor->refresh();
            $target->refresh();
            Gate::forUser($actor)->authorize('change-role', User::class);
            if ($role !== UserRole::Admin) {
                AdministratorContinuityGuard::ensureCanRemove($target);
            }
            $target->role = $role;
            $target->save();
        });
    }
}
