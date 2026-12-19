<?php

namespace App\Actions\Warehouses;

use App\Models\User;
use App\Models\Warehouse;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ReactivateWarehouse
{
    public function handle(
        User $actor,
        Warehouse $warehouse,
    ): void {
        DB::transaction(function () use ($actor, $warehouse): void {
            AdministratorContinuityLock::acquire();

            $actor->refresh();
            $warehouse->refresh();

            Gate::forUser($actor)
                ->authorize('reactivate', $warehouse);

            if ($warehouse->is_active) {
                return;
            }

            $warehouse->is_active = true;
            $warehouse->save();
        }, 3);
    }
}
