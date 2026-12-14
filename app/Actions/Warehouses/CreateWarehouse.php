<?php

namespace App\Actions\Warehouses;

use App\Models\User;
use App\Models\Warehouse;
use App\Support\WarehouseCodeNormalizer;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class CreateWarehouse
{
    public function handle(
        User $actor,
        string $code,
        string $name,
        string $address,
    ): Warehouse {
        $actor->refresh();

        Gate::forUser($actor)
            ->authorize('create', Warehouse::class);

        $normalizedCode = WarehouseCodeNormalizer::normalize($code);

        $validator = Validator::make([
            'name' => $name,
            'address' => $address,
            'code' => $normalizedCode,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'address' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:32', 'unique:warehouses,code', 'regex:/^[A-Z0-9-]{1,32}$/D'],
        ]);
        $validated = $validator->validated();

        $warehouse = new Warehouse;
        $warehouse->name = $validated['name'];
        $warehouse->address = $validated['address'];
        $warehouse->code = $validated['code'];

        $warehouse->save();

        return $warehouse;
    }
}
