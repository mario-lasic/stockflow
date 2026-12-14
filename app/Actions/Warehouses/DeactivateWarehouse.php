<?php

namespace App\Actions\Warehouses;

use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Gate;

class DeactivateWarehouse
{
    public function handle(
        User $actor,
        Warehouse $warehouse,
    ): void {
        $actor->refresh();
        $warehouse->refresh();

        Gate::forUser($actor)
            ->authorize('deactivate', $warehouse);

        if (! $warehouse->is_active) {
            return;
        }

        $warehouse->is_active = false;
        $warehouse->save();
    }
}
