<?php

namespace Tests\Feature\Database;

use App\Enums\UnitOfMeasurement;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProductConstraintsTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_and_category_can_be_persisted(): void
    {
        $category = Category::factory()->create(['name' => 'Components']);
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'sku' => 'DIN.912-M8',
            'name' => 'Socket Head Screw',
            'description' => 'Steel screw',
            'unit' => UnitOfMeasurement::Piece,
        ])->refresh();

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'category_id' => $category->id,
            'sku' => 'DIN.912-M8',
            'name' => 'Socket Head Screw',
            'description' => 'Steel screw',
            'unit' => 'pcs',
            'is_active' => true,
        ]);
        $this->assertTrue($product->category->is($category));
        $this->assertTrue($category->products()->sole()->is($product));
        $this->assertSame(UnitOfMeasurement::Piece, $product->unit);
    }

    public function test_database_defaults_product_to_active_and_description_is_optional(): void
    {
        DB::table('products')->insert($this->productData());
        $product = Product::query()->sole();

        $this->assertTrue($product->is_active);
        $this->assertNull($product->description);
    }

    public function test_distinct_skus_can_share_category_and_name(): void
    {
        $data = $this->productData();
        DB::table('products')->insert($data);
        DB::table('products')->insert(array_replace($data, ['sku' => 'CNC-002']));

        $this->assertDatabaseCount('products', 2);
    }

    #[DataProvider('activityStates')]
    public function test_sku_is_unique_across_categories_including_archived_products(bool $isActive): void
    {
        $firstCategory = Category::factory()->create(['name' => 'Components']);
        $secondCategory = Category::factory()->create(['name' => 'Tools']);
        $data = $this->productData(['category_id' => $firstCategory->id, 'is_active' => $isActive]);
        DB::table('products')->insert($data);
        $this->assertInsertRejected('products', $this->productData(['category_id' => $secondCategory->id]), '23505');

        $this->assertDatabaseCount('products', 1);
        $this->assertSame($isActive, Product::query()->sole()->is_active);
    }

    public static function activityStates(): array
    {
        return ['active' => [true], 'archived' => [false]];
    }

    public static function validSkus(): array
    {
        return [
            'minimum length' => ['A'],
            'maximum length' => [str_repeat('A', 64)],
            'numeric' => ['001'],
            'allowed punctuation' => ['DIN.912_M8-01'],
        ];
    }

    #[DataProvider('validSkus')]
    public function test_database_accepts_valid_sku(string $sku): void
    {
        DB::table('products')->insert($this->productData(['sku' => $sku]));

        $this->assertDatabaseHas('products', ['sku' => $sku]);
    }

    public static function validUnits(): array
    {
        return ['piece' => ['pcs'], 'kilogram' => ['kg'], 'meter' => ['m'], 'liter' => ['l']];
    }

    #[DataProvider('validUnits')]
    public function test_database_accepts_each_agreed_unit(string $unit): void
    {
        DB::table('products')->insert($this->productData(['unit' => $unit]));

        $this->assertDatabaseHas('products', ['unit' => $unit]);
    }

    public static function invalidProductData(): array
    {
        return [
            'lowercase SKU' => [['sku' => 'cnc-001'], '23514'],
            'mixed case SKU' => [['sku' => 'Cnc-001'], '23514'],
            'leading whitespace' => [['sku' => ' CNC-001'], '23514'],
            'trailing whitespace' => [['sku' => 'CNC-001 '], '23514'],
            'internal whitespace' => [['sku' => 'CNC 001'], '23514'],
            'trailing newline' => [['sku' => "CNC-001\n"], '23514'],
            'invalid punctuation' => [['sku' => 'CNC/001'], '23514'],
            'non-ASCII' => [['sku' => 'ČELIK-01'], '23514'],
            'empty SKU' => [['sku' => ''], '23514'],
            'SKU too long' => [['sku' => str_repeat('A', 65)], '22001'],
            'null SKU' => [['sku' => null], '23502'],
            'null category' => [['category_id' => null], '23502'],
            'unknown category' => [['category_id' => -1], '23503'],
            'null name' => [['name' => null], '23502'],
            'invalid unit' => [['unit' => 'box'], '23514'],
            'uppercase unit' => [['unit' => 'KG'], '23514'],
            'empty unit' => [['unit' => ''], '23514'],
            'null unit' => [['unit' => null], '23502'],
            'null activity' => [['is_active' => null], '23502'],
        ];
    }

    #[DataProvider('invalidProductData')]
    public function test_database_rejects_invalid_product_data(array $overrides, string $sqlState): void
    {
        $this->assertInsertRejected('products', $this->productData($overrides), $sqlState);

        $this->assertDatabaseCount('products', 0);
    }

    public function test_category_name_is_unique(): void
    {
        $data = ['name' => 'Tools', 'created_at' => now(), 'updated_at' => now()];
        DB::table('categories')->insert($data);
        $this->assertInsertRejected('categories', $data, '23505');

        $this->assertDatabaseCount('categories', 1);
    }

    public function test_category_name_is_required(): void
    {
        $this->assertInsertRejected('categories', ['name' => null], '23502');

        $this->assertDatabaseCount('categories', 0);
    }

    private function productData(array $overrides = []): array
    {
        return array_replace([
            'category_id' => array_key_exists('category_id', $overrides)
                ? $overrides['category_id']
                : Category::factory()->create()->id,
            'sku' => 'CNC-001',
            'name' => 'Carbide Insert',
            'unit' => 'pcs',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides);
    }

    private function assertInsertRejected(string $table, array $data, string $sqlState): void
    {
        try {
            DB::transaction(function () use ($table, $data): void {
                DB::table($table)->insert($data);
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, (string) $exception->getCode());
        }
    }
}
