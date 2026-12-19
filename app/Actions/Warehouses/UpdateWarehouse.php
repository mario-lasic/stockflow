<?php

namespace App\Actions\Warehouses;

use App\Models\User;
use App\Models\Warehouse;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class UpdateWarehouse
{
    public function handle(
        User $actor,
        Warehouse $warehouse,
        string $name,
        string $address,
    ): Warehouse {
        return DB::transaction(function () use ($actor, $warehouse, $name, $address): Warehouse {
            AdministratorContinuityLock::acquire();

            $actor->refresh();
            $warehouse->refresh();
            Gate::forUser($actor)
                ->authorize('update', $warehouse);

            $validator = Validator::make([
                'name' => $name,
                'address' => $address,
            ], [
                'name' => ['required', 'string', 'max:255'],
                'address' => ['required', 'string', 'max:255'],
            ]);
            $validator->validated();

            $warehouse->name = $name;
            $warehouse->address = $address;
            $warehouse->save();

            return $warehouse;
        }, 3);
    }
}
