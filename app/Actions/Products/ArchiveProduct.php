<?php

namespace App\Actions\Products;

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class ArchiveProduct
{
    public function handle(
        User $actor,
        Product $product,
    ): void {
        $product->refresh();

        Gate::forUser($actor)
            ->authorize('archive', $product);

        if (! $product->is_active) {
            return;
        }

        $product->is_active = false;
        $product->save();
    }
}
