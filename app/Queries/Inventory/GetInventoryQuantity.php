<?php

declare(strict_types=1);

namespace App\Queries\Inventory;

use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\ValueObjects\Quantity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

final class GetInventoryQuantity
{
    private const string ZERO = '0.000';

    /**
     * @throws AuthorizationException
     */
    public function handle(
        User $actor,
        Product $product,
        Warehouse $warehouse,
    ): Quantity {
        $product->refresh();

        Gate::forUser($actor)->authorize('view', $product);
        Gate::forUser($actor)->authorize('view', $warehouse);

        /** @var string|null $quantity */
        $quantity = InventoryBalance::query()
            ->where('product_id', $product->getKey())
            ->where('warehouse_id', $warehouse->getKey())
            ->value('quantity');

        return Quantity::fromString($quantity ?? self::ZERO, $product->unit);
    }
}
