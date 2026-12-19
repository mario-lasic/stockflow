<?php

namespace App\Actions\Suppliers;

use App\Models\Supplier;
use App\Models\User;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ReactivateSupplier
{
    public function handle(
        User $actor,
        Supplier $supplier,
    ): void {
        DB::transaction(function () use ($actor, $supplier): void {
            AdministratorContinuityLock::acquire();

            $supplier->refresh();

            Gate::forUser($actor)
                ->authorize('reactivate', $supplier);

            if ($supplier->is_active) {
                return;
            }

            $supplier->is_active = true;
            $supplier->save();
        }, 3);
    }
}
