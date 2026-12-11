<?php

namespace App\Support;

use App\Exceptions\Users\LastEligibleAdministratorException;
use App\Models\User;

class AdministratorContinuityGuard
{
    public static function ensureCanRemove(User $target): void
    {
        if (! $target->isEligibleAdministrator()) {
            return;
        }

        $hasAnotherEligibleAdministrator =
            User::query()
                ->eligibleAdministrators()
                ->whereKeyNot($target->id)
                ->exists();

        if (! $hasAnotherEligibleAdministrator) {
            throw new LastEligibleAdministratorException;
        }
    }
}
