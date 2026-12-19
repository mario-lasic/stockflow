<?php

namespace App\Actions\Products;

use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\User;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ArchiveProduct
{
    public function handle(
        User $actor,
        Product $product,
    ): void {
        DB::transaction(function () use ($actor, $product): void {
            AdministratorContinuityLock::acquire();

            $product->refresh();

            Gate::forUser($actor)
                ->authorize('archive', $product);

            if (! $product->is_active) {
                return;
            }

            if (InventoryBalance::query()
                ->where('product_id', $product->getKey())
                ->where('quantity', '>', 0)
                ->exists()) {
                throw ValidationException::withMessages([
                    'product' => 'A product with positive stock cannot be archived.',
                ]);
            }

            $product->is_active = false;
            $product->save();
        }, 3);
    }
}
