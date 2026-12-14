<?php

namespace App\Actions\Warehouses;

use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Gate;

class AssignWarehouse
{
    public function handle(
        User $actor,
        User $target,
        Warehouse $warehouse,
    ): void {
        Gate::forUser($actor)->authorize('assignWarehouses', $target);
        $target->warehouses()->syncWithoutDetaching([$warehouse->getKey()]);
    }
}
