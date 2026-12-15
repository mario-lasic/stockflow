<?php

namespace Tests\Feature\Database;

use App\Enums\UnitOfMeasurement;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductPersistenceRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_factory_creates_valid_products_without_overrides(): void
    {
        $products = Product::factory()->count(3)->create();

        $this->assertDatabaseCount('products', 3);
        $this->assertCount(3, $products->pluck('sku')->unique());

        foreach ($products as $product) {
            $product->refresh();

            $this->assertMatchesRegularExpression('/\A[A-Z0-9_.-]{1,64}\z/', $product->sku);
            $this->assertInstanceOf(UnitOfMeasurement::class, $product->unit);
            $this->assertInstanceOf(Category::class, $product->category);
            $this->assertTrue($product->is_active);
        }
    }

    public function test_product_description_can_exceed_255_characters(): void
    {
        $category = Category::factory()->create(['name' => 'Components']);
        $description = str_repeat('Industrial component. ', 20);

        DB::table('products')->insert([
            'category_id' => $category->id,
            'sku' => 'LONG-DESC-001',
            'name' => 'Industrial component',
            'description' => $description,
            'unit' => 'pcs',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame($description, Product::query()->sole()->description);
    }
}
