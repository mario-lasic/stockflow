<?php

namespace Tests\Feature\Inventory;

use App\Enums\UnitOfMeasurement;
use App\Enums\UserRole;
use App\Models\InventoryBalance;
use App\Models\InventoryMinimum;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Queries\Inventory\GetInventoryOverview;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InventoryOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_overview_contains_the_union_of_persisted_balances_and_configured_minimums(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create([
            'sku' => 'SHEET-01',
            'name' => 'Sheet Metal',
            'unit' => UnitOfMeasurement::Kilogram,
        ]);
        $minimumOnly = Warehouse::factory()->create(['code' => 'WH-A']);
        $both = Warehouse::factory()->create(['code' => 'WH-B']);
        $balanceOnly = Warehouse::factory()->create(['code' => 'WH-C']);
        $zeroMinimum = Warehouse::factory()->create(['code' => 'WH-D']);
        $zeroBalance = Warehouse::factory()->create(['code' => 'WH-E']);
        Warehouse::factory()->create(['code' => 'WH-F']);
        Product::factory()->create();

        $this->minimum($product, $minimumOnly, '2.000');
        $this->balance($product, $both, '2.000');
        $this->minimum($product, $both, '2.000');
        $this->balance($product, $balanceOnly, '0.125');
        $this->minimum($product, $zeroMinimum, '0.000');
        $this->balance($product, $zeroBalance, '0.000');

        $page = app(GetInventoryOverview::class)->handle($actor);

        $this->assertInstanceOf(LengthAwarePaginator::class, $page);
        $this->assertSame(5, $page->total());
        $this->assertSame([
            $minimumOnly->id,
            $both->id,
            $balanceOnly->id,
            $zeroMinimum->id,
            $zeroBalance->id,
        ], $page->getCollection()->pluck('warehouse_id')->all());
        $rows = $page->getCollection()->keyBy('warehouse_id');

        $row = $rows->get($minimumOnly->id);
        $this->assertSame($product->id, $row->product_id);
        $this->assertSame('SHEET-01', $row->sku);
        $this->assertSame('Sheet Metal', $row->product_name);
        $this->assertSame('WH-A', $row->warehouse_code);
        $this->assertSame($minimumOnly->name, $row->warehouse_name);
        $this->assertSame('kg', $row->unit);
        $this->assertSame('0.000', $row->quantity);
        $this->assertSame('2.000', $row->minimum_quantity);
        $this->assertTrue($row->is_low_stock);

        $this->assertSame('2.000', $rows->get($both->id)->quantity);
        $this->assertSame('2.000', $rows->get($both->id)->minimum_quantity);
        $this->assertFalse($rows->get($both->id)->is_low_stock);
        $this->assertSame('0.125', $rows->get($balanceOnly->id)->quantity);
        $this->assertNull($rows->get($balanceOnly->id)->minimum_quantity);
        $this->assertFalse($rows->get($balanceOnly->id)->is_low_stock);
        $this->assertSame('0.000', $rows->get($zeroMinimum->id)->minimum_quantity);
        $this->assertSame('0.000', $rows->get($zeroMinimum->id)->quantity);
        $this->assertFalse($rows->get($zeroMinimum->id)->is_low_stock);
        $this->assertSame('0.000', $rows->get($zeroBalance->id)->quantity);
        $this->assertNull($rows->get($zeroBalance->id)->minimum_quantity);

        foreach ($rows as $item) {
            $this->assertSame('2.125', $item->total_quantity);
        }

        $this->assertDatabaseCount('inventory_balances', 3);
        $this->assertDatabaseCount('inventory_minimums', 3);
    }

    public function test_minimum_only_product_has_zero_total_and_low_stock_without_a_balance(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $warehouse = Warehouse::factory()->create();
        $this->minimum($product, $warehouse, '2.000');

        $row = app(GetInventoryOverview::class)->handle($actor, lowStockOnly: true)->getCollection()->sole();

        $this->assertSame('0.000', $row->quantity);
        $this->assertSame('0.000', $row->total_quantity);
        $this->assertTrue($row->is_low_stock);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_overview_is_empty_when_no_pair_has_a_balance_or_minimum(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        Product::factory()->create();
        Warehouse::factory()->create();

        $page = app(GetInventoryOverview::class)->handle($actor);

        $this->assertSame(0, $page->total());
        $this->assertSame([], $page->items());
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->assertDatabaseCount('inventory_minimums', 0);
    }

    public static function assignedRoles(): array
    {
        return [
            'manager' => [UserRole::Manager],
            'operator' => [UserRole::Operator],
        ];
    }

    #[DataProvider('assignedRoles')]
    public function test_rows_counts_and_totals_only_include_authorized_warehouses(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $first = Warehouse::factory()->create(['code' => 'WH-A']);
        $second = Warehouse::factory()->create(['code' => 'WH-B']);
        $hidden = Warehouse::factory()->create(['code' => 'WH-C']);
        $hiddenMinimumOnly = Warehouse::factory()->create(['code' => 'WH-D']);
        $first->users()->attach($actor->id);
        $second->users()->attach($actor->id);
        $this->balance($product, $first, '0.100');
        $this->balance($product, $second, '0.200');
        $this->balance($product, $hidden, '90.000');
        $this->minimum($product, $hiddenMinimumOnly, '10.000');

        $page = app(GetInventoryOverview::class)->handle($actor);

        $this->assertSame(2, $page->total());
        $this->assertSame([$first->id, $second->id], $page->getCollection()->pluck('warehouse_id')->all());
        foreach ($page->items() as $row) {
            $this->assertSame('0.300', $row->total_quantity);
        }
    }

    public function test_admin_totals_are_per_product_and_can_exceed_the_per_pair_maximum(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $otherProduct = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $first = Warehouse::factory()->create();
        $second = Warehouse::factory()->create();
        $this->balance($product, $first, '999999999999.999');
        $this->balance($product, $second, '0.001');
        $this->balance($otherProduct, $first, '7.000');

        $page = app(GetInventoryOverview::class)->handle($actor);
        $rows = $page->getCollection()->groupBy('product_id');

        $this->assertSame(3, $page->total());
        foreach ($rows->get($product->id) as $row) {
            $this->assertSame('1000000000000.000', $row->total_quantity);
        }
        $this->assertSame('7.000', $rows->get($otherProduct->id)->sole()->total_quantity);
    }

    public function test_warehouse_and_low_stock_filters_do_not_narrow_the_authorized_product_total(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $first = Warehouse::factory()->create();
        $second = Warehouse::factory()->create();
        $hidden = Warehouse::factory()->create();
        $first->users()->attach($actor->id);
        $second->users()->attach($actor->id);
        $this->balance($product, $first, '1.125');
        $this->minimum($product, $first, '2.000');
        $this->balance($product, $second, '3.250');
        $this->minimum($product, $second, '3.250');
        $this->balance($product, $hidden, '99.000');
        $query = app(GetInventoryOverview::class);

        $low = $query->handle($actor, lowStockOnly: true);
        $filtered = $query->handle($actor, warehouseId: $first->id, lowStockOnly: true);
        $denied = $query->handle($actor, warehouseId: $hidden->id);

        $this->assertSame(1, $low->total());
        $this->assertSame('4.375', $low->getCollection()->sole()->total_quantity);
        $this->assertSame(1, $filtered->total());
        $row = $filtered->getCollection()->sole();
        $this->assertSame($first->id, $row->warehouse_id);
        $this->assertSame('4.375', $row->total_quantity);
        $this->assertSame(0, $denied->total());
        $this->assertSame([], $denied->items());
        $this->assertSame(0, $query->handle($actor, warehouseId: $second->id, lowStockOnly: true)->total());
    }

    public function test_explicit_warehouse_filter_and_search_can_be_combined(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $first = Warehouse::factory()->create();
        $second = Warehouse::factory()->create();
        $matched = Product::factory()->create(['sku' => 'BA-001', 'name' => 'Ball Bearing']);
        $other = Product::factory()->create(['sku' => 'ZZ-002', 'name' => 'Socket Screw']);
        $this->balance($matched, $first, '1.000');
        $this->balance($matched, $second, '2.000');
        $this->balance($other, $first, '3.000');
        $query = app(GetInventoryOverview::class);

        $byName = $query->handle($actor, warehouseId: $first->id, search: '  bearing  ');
        $bySku = $query->handle($actor, warehouseId: $first->id, search: 'ba-001');

        foreach ([$byName, $bySku] as $page) {
            $this->assertSame(1, $page->total());
            $row = $page->getCollection()->sole();
            $this->assertSame($matched->id, $row->product_id);
            $this->assertSame($first->id, $row->warehouse_id);
            $this->assertSame('3.000', $row->total_quantity);
        }
    }

    public static function literalSearchTerms(): array
    {
        return [
            'percent' => ['%'],
            'underscore' => ['_'],
            'escape character' => ['!'],
        ];
    }

    #[DataProvider('literalSearchTerms')]
    public function test_search_treats_wildcards_as_literals(string $term): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->create();
        $matched = Product::factory()->create(['sku' => 'LIT-001', 'name' => 'Special '.$term.' Item']);
        $other = Product::factory()->create(['sku' => 'LIT-002', 'name' => 'Ordinary Item']);
        $this->balance($matched, $warehouse, '1.000');
        $this->balance($other, $warehouse, '1.000');

        $page = app(GetInventoryOverview::class)->handle($actor, search: $term);

        $this->assertSame(1, $page->total());
        $this->assertSame($matched->id, $page->getCollection()->sole()->product_id);
    }

    public function test_pagination_is_stable_and_counts_only_filtered_authorized_rows(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $warehouse = Warehouse::factory()->create();
        $hidden = Warehouse::factory()->create();
        $warehouse->users()->attach($actor->id);
        foreach (range(17, 1) as $number) {
            $product = Product::factory()->create([
                'sku' => sprintf('PART-%02d', $number),
                'name' => sprintf('Component %02d', $number),
            ]);
            $this->balance($product, $warehouse, '1.000');
            $this->balance($product, $hidden, '10.000');
        }
        $query = app(GetInventoryOverview::class);

        $first = $query->handle($actor);
        $second = $query->handle($actor, page: 2);
        $searched = $query->handle($actor, search: 'PART-17');

        $this->assertSame(17, $first->total());
        $this->assertSame(15, $first->perPage());
        $this->assertCount(15, $first->items());
        $this->assertSame(2, $second->currentPage());
        $this->assertSame(['PART-16', 'PART-17'], $second->getCollection()->pluck('sku')->all());
        $this->assertSame(
            array_map(fn (int $number): string => sprintf('PART-%02d', $number), range(1, 15)),
            $first->getCollection()->pluck('sku')->all(),
        );
        $this->assertSame(1, $searched->total());
        $this->assertSame('PART-17', $searched->getCollection()->sole()->sku);
        foreach ([...$first->items(), ...$second->items()] as $row) {
            $this->assertSame('1.000', $row->total_quantity);
        }
    }

    #[DataProvider('assignedRoles')]
    public function test_unassigned_user_sees_empty_overview_even_after_a_previous_assignment(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $warehouse->users()->attach($actor->id);
        $this->minimum($product, $warehouse, '2.000');
        $query = app(GetInventoryOverview::class);
        $this->assertSame(1, $query->handle($actor)->total());
        $warehouse->users()->detach($actor->id);

        $page = $query->handle($actor);

        $this->assertSame(0, $page->total());
        $this->assertSame([], $page->items());
    }

    public function test_stale_administrator_instance_loses_global_inventory_scope_after_role_change(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create();
        $assigned = Warehouse::factory()->create();
        $hidden = Warehouse::factory()->create();
        $assigned->users()->attach($actor->id);
        $this->balance($product, $assigned, '1.000');
        $this->balance($product, $hidden, '8.000');
        DB::table('users')->where('id', $actor->id)->update(['role' => UserRole::Operator->value]);

        $page = app(GetInventoryOverview::class)->handle($actor);

        $this->assertSame(1, $page->total());
        $this->assertSame($assigned->id, $page->getCollection()->sole()->warehouse_id);
        $this->assertSame('1.000', $page->getCollection()->sole()->total_quantity);
    }

    public static function revokedEligibility(): array
    {
        return [
            'deactivated' => [['is_active' => false]],
            'unverified' => [['email_verified_at' => null]],
        ];
    }

    #[DataProvider('revokedEligibility')]
    public function test_current_ineligible_actor_cannot_read_overview(array $overrides): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        DB::table('users')->where('id', $actor->id)->update($overrides);

        $this->expectException(AuthorizationException::class);

        app(GetInventoryOverview::class)->handle($actor);
    }

    public function test_existing_zero_balance_for_retired_records_remains_visible_to_authorized_actor(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create(['is_active' => false]);
        $warehouse = Warehouse::factory()->inactive()->create();
        $this->balance($product, $warehouse, '0.000');

        $row = app(GetInventoryOverview::class)->handle($actor)->getCollection()->sole();

        $this->assertFalse($row->product_is_active);
        $this->assertFalse($row->warehouse_is_active);
        $this->assertSame('0.000', $row->total_quantity);
    }

    private function balance(Product $product, Warehouse $warehouse, string $quantity): void
    {
        InventoryBalance::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'quantity' => $quantity,
        ]);
    }

    private function minimum(Product $product, Warehouse $warehouse, string $minimum): void
    {
        InventoryMinimum::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'minimum_quantity' => $minimum,
        ]);
    }
}
