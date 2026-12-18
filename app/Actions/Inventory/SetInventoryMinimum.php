<?php

namespace App\Actions\Inventory;

use App\Models\InventoryMinimum;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\ValueObjects\Quantity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class SetInventoryMinimum
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(
        User $actor,
        Product $product,
        Warehouse $warehouse,
        ?string $minimumQuantity,
    ): void {
        Gate::forUser($actor)
            ->authorize('view', $product);

        Gate::forUser($actor)
            ->authorize('configureMinimumStock', $warehouse);

        $product->refresh();

        if ($minimumQuantity === null) {
            InventoryMinimum::query()
                ->where('product_id', $product->getKey())
                ->where('warehouse_id', $warehouse->getKey())
                ->delete();

            return;
        }

        try {
            $quantity = Quantity::fromString($minimumQuantity, $product->unit);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'minimum_quantity' => $exception->getMessage(),
            ]);
        }

        $now = now();

        InventoryMinimum::query()
            ->upsert(
                [
                    [
                        'product_id' => $product->getKey(),
                        'warehouse_id' => $warehouse->getKey(),
                        'minimum_quantity' => $quantity->toDecimal(),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                ],
                uniqueBy: ['product_id', 'warehouse_id'],
                update: ['minimum_quantity', 'updated_at'],
            );
    }
}
