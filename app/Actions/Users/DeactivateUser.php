<?php

namespace App\Actions\Users;

use App\Exceptions\Users\LastEligibleAdministratorException;
use App\Models\User;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DeactivateUser
{
    /**
     * @throws \Throwable
     */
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

            if ($target->isEligibleAdministrator()) {
                $hasAnotherEligibleAdministrator =
                    User::query()
                        ->eligibleAdministrators()
                        ->whereKeyNot($target->id)
                        ->exists();
                if (! $hasAnotherEligibleAdministrator) {
                    throw new LastEligibleAdministratorException;
                }
            }

            $target->is_active = false;

            $target->save();
        });
    }
}
