<?php

namespace App\Actions\Users;

use App\Models\User;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ReactivateUser
{
    public function handle(
        User $actor,
        User $target,
    ): void {
        DB::transaction(function () use ($actor, $target) {
            AdministratorContinuityLock::acquire();
            $actor->refresh();
            $target->refresh();
            Gate::forUser($actor)->authorize('reactivate', User::class);
            if ($target->is_active) {
                return;
            }
            $target->is_active = true;
            $target->save();
        });
    }
}
