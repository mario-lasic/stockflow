<?php

namespace App\Actions\Products;

use App\Enums\UnitOfMeasurement;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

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

        $product->name = $validated['name'];
        $product->description = $validated['description'];
        $product->unit = $validated['unit'];

        $product->category()
            ->associate($validated['category_id']);

        $product->save();

        return $product;
    }
}
