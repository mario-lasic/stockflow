<?php

namespace Tests\Feature\Database;

use App\Enums\UnitOfMeasurement;
use App\Models\InventoryMinimum;
use App\Models\Product;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InventoryMinimumConstraintsTest extends TestCase
{
    use RefreshDatabase;

    public function test_minimum_factory_persists_exact_quantity_and_relations(): void
    {
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $warehouse = Warehouse::factory()->create();

        $minimum = InventoryMinimum::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'minimum_quantity' => '0.125',
        ])->refresh();

        $this->assertSame('0.125', $minimum->minimum_quantity);
        $this->assertTrue($minimum->product->is($product));
        $this->assertTrue($minimum->warehouse->is($warehouse));
        $this->assertInstanceOf(CarbonImmutable::class, $minimum->created_at);
        $this->assertInstanceOf(CarbonImmutable::class, $minimum->updated_at);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_minimum_guards_business_attributes(): void
    {
        $minimum = new InventoryMinimum;

        $this->assertFalse($minimum->isFillable('product_id'));
        $this->assertFalse($minimum->isFillable('warehouse_id'));
        $this->assertFalse($minimum->isFillable('minimum_quantity'));
    }

    public function test_configured_zero_and_maximum_round_trip_exactly(): void
    {
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $zero = InventoryMinimum::factory()->create([
            'product_id' => $product->id,
            'minimum_quantity' => '0',
        ])->refresh();
        $maximum = InventoryMinimum::factory()->create([
            'product_id' => $product->id,
            'minimum_quantity' => '999999999999.999',
        ])->refresh();

        $this->assertSame('0.000', $zero->minimum_quantity);
        $this->assertSame('999999999999.999', $maximum->minimum_quantity);
    }

    public function test_database_rejects_duplicate_pairs(): void
    {
        $data = $this->minimumData();
        DB::table('inventory_minimums')->insert($data);

        $this->assertInsertRejected($data, '23505');

        $this->assertDatabaseCount('inventory_minimums', 1);
    }

    public function test_database_requires_explicit_minimum_quantity(): void
    {
        $data = $this->minimumData();
        unset($data['minimum_quantity']);

        $this->assertInsertRejected($data, '23502');

        $this->assertDatabaseCount('inventory_minimums', 0);
    }

    public static function invalidMinimumData(): array
    {
        return [
            'missing product' => [['product_id' => null], '23502'],
            'missing warehouse' => [['warehouse_id' => null], '23502'],
            'unknown product' => [['product_id' => -1], '23503'],
            'unknown warehouse' => [['warehouse_id' => -1], '23503'],
            'null minimum' => [['minimum_quantity' => null], '23502'],
            'negative quantity' => [['minimum_quantity' => '-0.001'], '23514'],
            'not a number' => [['minimum_quantity' => 'NaN'], '23514'],
            'above maximum' => [['minimum_quantity' => '1000000000000.000'], '22003'],
        ];
    }

    #[DataProvider('invalidMinimumData')]
    public function test_database_rejects_invalid_minimum_data(array $overrides, string $sqlState): void
    {
        $this->assertInsertRejected(array_replace($this->minimumData(), $overrides), $sqlState);

        $this->assertDatabaseCount('inventory_minimums', 0);
    }

    public static function parentTables(): array
    {
        return [
            'product' => ['products', 'product_id'],
            'warehouse' => ['warehouses', 'warehouse_id'],
        ];
    }

    #[DataProvider('parentTables')]
    public function test_database_prevents_deletion_of_referenced_parent(string $table, string $foreignKey): void
    {
        $data = $this->minimumData();
        DB::table('inventory_minimums')->insert($data);

        try {
            DB::transaction(function () use ($data, $table, $foreignKey): void {
                DB::table($table)->where('id', $data[$foreignKey])->delete();
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame('23503', (string) $exception->getCode());
        }

        $this->assertDatabaseCount('inventory_minimums', 1);
        $this->assertDatabaseHas($table, ['id' => $data[$foreignKey]]);
    }

    private function minimumData(): array
    {
        return [
            'product_id' => Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram])->id,
            'warehouse_id' => Warehouse::factory()->create()->id,
            'minimum_quantity' => '2.000',
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function assertInsertRejected(array $data, string $sqlState): void
    {
        try {
            DB::transaction(function () use ($data): void {
                DB::table('inventory_minimums')->insert($data);
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, (string) $exception->getCode());
        }
    }
}
