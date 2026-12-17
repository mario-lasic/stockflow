<?php

namespace App\Actions\Suppliers;

use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class ArchiveSupplier
{
    public function handle(
        User $actor,
        Supplier $supplier,
    ): void {
        $supplier->refresh();

        Gate::forUser($actor)
            ->authorize('archive', $supplier);

        if (! $supplier->is_active) {
            return;
        }

        $supplier->is_active = false;
        $supplier->save();
    }
}
