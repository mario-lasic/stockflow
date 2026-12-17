<?php

namespace App\Actions\Products;

use App\Enums\UnitOfMeasurement;
use App\Models\Product;
use App\Models\User;
use App\Support\ProductSkuNormalizer;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CreateProduct
{
    public function handle(
        User $actor,
        int $categoryId,
        string $sku,
        string $name,
        ?string $description,
        string $unit,
    ): Product {
        $actor->refresh();

        Gate::forUser($actor)
            ->authorize('create', Product::class);

        $sku = ProductSkuNormalizer::normalize($sku);

        $validator = Validator::make([
            'category_id' => $categoryId,
            'sku' => $sku,
            'name' => $name,
            'description' => $description,
            'unit' => $unit,
        ], [
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'sku' => [
                'bail',
                'required',
                'string',
                'max:64',
                'regex:/^[A-Z0-9_.-]{1,64}$/D',
                Rule::unique('products', 'sku'),
            ],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'unit' => ['required', Rule::enum(UnitOfMeasurement::class)],
        ]);
        $validated = $validator->validate();

        $product = new Product;

        $product->sku = $validated['sku'];
        $product->name = $validated['name'];
        $product->description = $validated['description'];
        $product->unit = $validated['unit'];

        $product->category()
            ->associate($validated['category_id']);

        $product->save();

        return $product;
    }
}
