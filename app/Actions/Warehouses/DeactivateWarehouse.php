<?php

namespace App\Actions\Warehouses;

use App\Models\InventoryBalance;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class DeactivateWarehouse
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
                ->authorize('deactivate', $warehouse);

            if (! $warehouse->is_active) {
                return;
            }

            if (InventoryBalance::query()
                ->where('warehouse_id', $warehouse->getKey())
                ->where('quantity', '>', 0)
                ->exists()) {
                throw ValidationException::withMessages([
                    'warehouse' => 'A warehouse with positive stock cannot be deactivated.',
                ]);
            }

            $warehouse->is_active = false;
            $warehouse->save();
        }, 3);
    }
}
