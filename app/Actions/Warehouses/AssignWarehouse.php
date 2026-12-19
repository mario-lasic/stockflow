<?php

namespace App\Actions\Warehouses;

use App\Models\User;
use App\Models\Warehouse;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AssignWarehouse
{
    public function handle(
        User $actor,
        User $target,
        Warehouse $warehouse,
    ): void {
        DB::transaction(function () use ($actor, $target, $warehouse): void {
            AdministratorContinuityLock::acquire();

            Gate::forUser($actor)->authorize('assignWarehouses', $target);
            $target->warehouses()->syncWithoutDetaching([$warehouse->getKey()]);
        }, 3);
    }
}
