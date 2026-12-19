<?php

namespace App\Actions\Products;

use App\Models\Product;
use App\Models\User;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ReactivateProduct
{
    public function handle(
        User $actor,
        Product $product,
    ): void {
        DB::transaction(function () use ($actor, $product): void {
            AdministratorContinuityLock::acquire();

            $product->refresh();

            Gate::forUser($actor)
                ->authorize('reactivate', $product);

            if ($product->is_active) {
                return;
            }

            $product->is_active = true;
            $product->save();
        }, 3);
    }
}
