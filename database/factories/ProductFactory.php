<?php

namespace Database\Factories;

use App\Enums\UnitOfMeasurement;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'category_id' => Category::factory(),
            'name' => $this->faker->name(),
            'sku' => fake()->unique()->numerify('PRD-##########'),
            'unit' => UnitOfMeasurement::Piece,
            'description' => $this->faker->text(),
        ];
    }
}
