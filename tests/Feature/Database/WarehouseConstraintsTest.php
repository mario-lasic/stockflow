<?php

namespace Tests\Feature\Database;

use App\Models\Warehouse;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WarehouseConstraintsTest extends TestCase
{
    use RefreshDatabase;

    public function test_warehouse_can_be_created(): void
    {
        $warehouse = Warehouse::factory()->create([
            'code' => 'WH-001',
            'name' => 'Main Warehouse',
            'address' => 'Industrial Road 10',
        ]);

        $this->assertDatabaseHas('warehouses', [
            'id' => $warehouse->id,
            'code' => 'WH-001',
            'name' => 'Main Warehouse',
            'address' => 'Industrial Road 10',
            'is_active' => true,
        ]);
    }

    public function test_database_defaults_warehouse_to_active(): void
    {
        DB::table('warehouses')->insert($this->warehouseData());

        $warehouse = Warehouse::query()->sole();

        $this->assertTrue($warehouse->is_active);
    }

    public function test_inactive_warehouse_can_be_persisted(): void
    {
        DB::table('warehouses')->insert(
            $this->warehouseData(['is_active' => false]),
        );

        $warehouse = Warehouse::query()->sole();

        $this->assertFalse($warehouse->is_active);
    }

    public function test_distinct_warehouse_codes_are_accepted(): void
    {
        DB::table('warehouses')->insert($this->warehouseData());

        DB::table('warehouses')->insert(
            $this->warehouseData(['code' => 'WH-002']),
        );

        $this->assertDatabaseCount('warehouses', 2);
    }

    public function test_duplicate_warehouse_code_is_rejected(): void
    {
        DB::table('warehouses')->insert($this->warehouseData());

        $this->assertInsertRejected(
            $this->warehouseData(),
            '23505',
        );

        $this->assertDatabaseCount('warehouses', 1);
    }

    public function test_inactive_warehouse_code_cannot_be_reused(): void
    {
        DB::table('warehouses')->insert(
            $this->warehouseData(['is_active' => false]),
        );

        $this->assertInsertRejected(
            $this->warehouseData(),
            '23505',
        );

        $this->assertDatabaseCount('warehouses', 1);
    }

    public static function invalidWarehouseData(): array
    {
        return [
            'lowercase code' => [
                ['code' => 'wh-001'], '23514',
            ],
            'mixed case code' => [
                ['code' => 'Wh-001'], '23514',
            ],
            'leading whitespace' => [
                ['code' => ' WH-001'], '23514',
            ],
            'trailing whitespace' => [
                ['code' => 'WH-001 '], '23514',
            ],
            'internal whitespace' => [
                ['code' => 'WH 001'], '23514',
            ],
            'underscore' => [
                ['code' => 'WH_001'], '23514',
            ],
            'special character' => [
                ['code' => 'WH@001'], '23514',
            ],
            'non-ASCII character' => [
                ['code' => 'WH-Č'], '23514',
            ],
            'empty code' => [
                ['code' => ''], '23514',
            ],
            'code too long' => [
                ['code' => str_repeat('A', 33)], '22001',
            ],
            'null code' => [
                ['code' => null], '23502',
            ],
            'null name' => [
                ['name' => null], '23502',
            ],
            'null address' => [
                ['address' => null], '23502',
            ],
            'null activity status' => [
                ['is_active' => null], '23502',
            ],
        ];
    }

    #[DataProvider('invalidWarehouseData')]
    public function test_database_rejects_invalid_warehouse_data(
        array $overrides,
        string $expectedSqlState,
    ): void {
        $this->assertInsertRejected(
            $this->warehouseData($overrides),
            $expectedSqlState,
        );

        $this->assertDatabaseCount('warehouses', 0);
    }

    public function test_warehouse_code_length_boundaries_are_accepted(): void
    {
        DB::table('warehouses')->insert(
            $this->warehouseData(['code' => 'A']),
        );

        DB::table('warehouses')->insert(
            $this->warehouseData([
                'code' => str_repeat('A', 32),
            ]),
        );

        $this->assertDatabaseCount('warehouses', 2);
    }

    private function warehouseData(array $overrides = []): array
    {
        return array_replace([
            'code' => 'WH-001',
            'name' => 'Main Warehouse',
            'address' => 'Industrial Road 10',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides);
    }

    private function assertInsertRejected(
        array $data,
        string $expectedSqlState,
    ): void {
        try {
            DB::transaction(function () use ($data): void {
                DB::table('warehouses')->insert($data);
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame(
                $expectedSqlState,
                (string) $exception->getCode(),
            );
        }
    }
}
