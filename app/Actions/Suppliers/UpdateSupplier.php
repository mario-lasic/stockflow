<?php

namespace App\Actions\Suppliers;

use App\Models\Supplier;
use App\Models\User;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class UpdateSupplier
{
    public function handle(
        User $actor,
        Supplier $supplier,
        string $name,
        ?string $contactName,
        ?string $email,
        ?string $phone,
        ?string $address,
    ): Supplier {
        return DB::transaction(function () use ($actor, $supplier, $name, $contactName, $email, $phone, $address): Supplier {
            AdministratorContinuityLock::acquire();

            $supplier->refresh();

            Gate::forUser($actor)->authorize('update', $supplier);

            $validator = Validator::make([
                'name' => $name,
                'contact_name' => $contactName,
                'email' => $email,
                'phone' => $phone,
                'address' => $address,
            ], [
                'name' => ['required', 'string', 'max:255'],
                'contact_name' => ['nullable', 'string', 'max:255'],
                'email' => ['nullable', 'string', 'email', 'max:254'],
                'phone' => ['nullable', 'string', 'max:50'],
                'address' => ['nullable', 'string'],
            ]);

            $validated = $validator->validate();

            $supplier->name = $validated['name'];
            $supplier->contact_name = $validated['contact_name'];
            $supplier->email = $validated['email'];
            $supplier->phone = $validated['phone'];
            $supplier->address = $validated['address'];

            $supplier->save();

            return $supplier;
        }, 3);
    }
}
