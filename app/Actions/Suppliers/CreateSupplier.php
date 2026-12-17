<?php

namespace App\Actions\Suppliers;

use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class CreateSupplier
{
    public function handle(
        User $actor,
        string $name,
        ?string $contactName,
        ?string $email,
        ?string $phone,
        ?string $address,
    ): Supplier {
        Gate::forUser($actor)->authorize('create', Supplier::class);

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

        $supplier = new Supplier;
        $supplier->name = $validated['name'];
        $supplier->contact_name = $validated['contact_name'];
        $supplier->email = $validated['email'];
        $supplier->phone = $validated['phone'];
        $supplier->address = $validated['address'];

        $supplier->save();

        return $supplier;
    }
}
