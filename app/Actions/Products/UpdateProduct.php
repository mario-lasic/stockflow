<?php

namespace App\Actions\Products;

use App\Enums\UnitOfMeasurement;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UpdateProduct
{
    public function handle(
        User $actor,
        Product $product,
        int $categoryId,
        string $name,
        ?string $description,
        string $unit,
    ): Product {
        return DB::transaction(function () use ($actor, $product, $categoryId, $name, $description, $unit): Product {
            AdministratorContinuityLock::acquire();

            $actor->refresh();
            $product->refresh();

            Gate::forUser($actor)
                ->authorize('update', $product);

            $validator = Validator::make([
                'category_id' => $categoryId,
                'name' => $name,
                'description' => $description,
                'unit' => $unit,
            ], [
                'category_id' => ['required', 'integer', 'exists:categories,id'],
                'name' => ['required', 'string', 'max:255'],
                'description' => ['nullable', 'string'],
                'unit' => ['required', Rule::enum(UnitOfMeasurement::class)],
            ]);
            $validated = $validator->validate();

            $newUnit = UnitOfMeasurement::from($unit);

            if ($product->unit !== $newUnit && StockMovement::query()
                ->where('product_id', $product->getKey())
                ->exists()) {
                throw ValidationException::withMessages([
                    'unit' => 'The unit of measure cannot be changed after the first stock movement.',
                ]);
            }

            $product->name = $validated['name'];
            $product->description = $validated['description'];
            $product->unit = $newUnit;

            $product->category()
                ->associate($validated['category_id']);

            $product->save();

            return $product;
        }, 3);
    }
}
