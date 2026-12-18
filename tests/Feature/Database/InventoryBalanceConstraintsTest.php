<?php

namespace Tests\Feature\Database;

use App\Enums\UnitOfMeasurement;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InventoryBalanceConstraintsTest extends TestCase
{
    use RefreshDatabase;

    public function test_balance_model_starts_at_zero_and_guards_its_business_attributes(): void
    {
        $balance = new InventoryBalance;

        $this->assertSame('0.000', $balance->quantity);
        $this->assertFalse($balance->isFillable('product_id'));
        $this->assertFalse($balance->isFillable('warehouse_id'));
        $this->assertFalse($balance->isFillable('quantity'));
    }

    public function test_balance_factory_persists_zero_and_relations(): void
    {
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();

        $balance = InventoryBalance::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
        ])->refresh();

        $this->assertSame('0.000', $balance->quantity);
        $this->assertTrue($balance->product->is($product));
        $this->assertTrue($balance->warehouse->is($warehouse));
        $this->assertInstanceOf(CarbonImmutable::class, $balance->created_at);
        $this->assertInstanceOf(CarbonImmutable::class, $balance->updated_at);
    }

    public function test_database_defaults_quantity_to_zero(): void
    {
        DB::table('inventory_balances')->insert($this->pairData());

        $this->assertSame('0.000', InventoryBalance::query()->sole()->quantity);
    }

    public static function exactQuantities(): array
    {
        return [
            'zero' => ['0', '0.000'],
            'tenths' => ['0.1', '0.100'],
            'smallest positive quantity' => ['0.001', '0.001'],
            'maximum quantity' => ['999999999999.999', '999999999999.999'],
        ];
    }

    #[DataProvider('exactQuantities')]
    public function test_database_round_trip_returns_exact_decimal_string(string $quantity, string $expected): void
    {
        DB::table('inventory_balances')->insert([
            ...$this->pairData(),
            'quantity' => $quantity,
        ]);

        $this->assertSame($expected, InventoryBalance::query()->sole()->quantity);
    }

    public function test_only_one_balance_can_exist_per_product_and_warehouse_pair(): void
    {
        $data = $this->pairData();
        DB::table('inventory_balances')->insert($data);

        $this->assertInsertRejected($data, '23505');

        $this->assertDatabaseCount('inventory_balances', 1);
    }

    public function test_products_and_warehouses_can_each_have_multiple_distinct_pairs(): void
    {
        $firstProduct = Product::factory()->create();
        $secondProduct = Product::factory()->create();
        $firstWarehouse = Warehouse::factory()->create();
        $secondWarehouse = Warehouse::factory()->create();

        foreach ([
            [$firstProduct, $firstWarehouse],
            [$firstProduct, $secondWarehouse],
            [$secondProduct, $firstWarehouse],
        ] as [$product, $warehouse]) {
            DB::table('inventory_balances')->insert([
                'product_id' => $product->id,
                'warehouse_id' => $warehouse->id,
                'quantity' => '0.000',
            ]);
        }

        $this->assertDatabaseCount('inventory_balances', 3);
    }

    public static function invalidBalanceData(): array
    {
        return [
            'missing product' => [['product_id' => null], '23502'],
            'missing warehouse' => [['warehouse_id' => null], '23502'],
            'unknown product' => [['product_id' => -1], '23503'],
            'unknown warehouse' => [['warehouse_id' => -1], '23503'],
            'null quantity' => [['quantity' => null], '23502'],
            'negative quantity' => [['quantity' => '-0.001'], '23514'],
            'not a number' => [['quantity' => 'NaN'], '23514'],
            'above maximum' => [['quantity' => '1000000000000.000'], '22003'],
        ];
    }

    #[DataProvider('invalidBalanceData')]
    public function test_database_rejects_invalid_balance_data(array $overrides, string $sqlState): void
    {
        $this->assertInsertRejected(array_replace($this->pairData(), $overrides), $sqlState);

        $this->assertDatabaseCount('inventory_balances', 0);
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
        $data = $this->pairData();
        DB::table('inventory_balances')->insert($data);

        try {
            DB::transaction(function () use ($data, $table, $foreignKey): void {
                DB::table($table)->where('id', $data[$foreignKey])->delete();
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame('23503', (string) $exception->getCode());
        }

        $this->assertDatabaseCount('inventory_balances', 1);
        $this->assertDatabaseHas($table, ['id' => $data[$foreignKey]]);
    }

    private function pairData(): array
    {
        return [
            'product_id' => Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram])->id,
            'warehouse_id' => Warehouse::factory()->create()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function assertInsertRejected(array $data, string $sqlState): void
    {
        try {
            DB::transaction(function () use ($data): void {
                DB::table('inventory_balances')->insert($data);
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, (string) $exception->getCode());
        }
    }
}
