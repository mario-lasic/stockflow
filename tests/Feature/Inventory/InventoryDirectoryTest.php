<?php

namespace Tests\Feature\Inventory;

use App\Enums\UnitOfMeasurement;
use App\Enums\UserRole;
use App\Models\InventoryBalance;
use App\Models\InventoryMinimum;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InventoryDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return [
            'administrator' => [UserRole::Admin],
            'manager' => [UserRole::Manager],
            'operator' => [UserRole::Operator],
        ];
    }

    #[DataProvider('roles')]
    public function test_eligible_users_can_open_inventory_from_sidebar(UserRole $role): void
    {
        $this->signIn($role);

        $this->get(route('inventory.index'))
            ->assertOk()
            ->assertSeeHtml('data-test="inventory-link"')
            ->assertSee('No inventory found');
    }

    public function test_guest_cannot_open_inventory(): void
    {
        $this->get(route('inventory.index'))->assertRedirect(route('login'));
    }

    public function test_deactivated_user_cannot_open_inventory(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin, 'is_active' => false]);
        $this->actingAsWithValidSession($actor);

        $this->get(route('inventory.index'))->assertRedirect(route('login'));
    }

    public function test_operator_sees_only_assigned_inventory_and_cannot_configure_minimums(): void
    {
        $actor = $this->signIn(UserRole::Operator);
        $product = Product::factory()->create([
            'sku' => 'INV-WIRE',
            'name' => 'Copper Wire',
            'unit' => UnitOfMeasurement::Kilogram,
        ]);
        $first = Warehouse::factory()->create(['name' => 'Accessible Warehouse A']);
        $second = Warehouse::factory()->create(['name' => 'Accessible Warehouse B']);
        $hidden = Warehouse::factory()->create(['name' => 'Restricted Warehouse']);
        $actor->warehouses()->attach([$first->id, $second->id]);
        $this->balance($product, $first, '0.100');
        $this->balance($product, $second, '0.200');
        $this->balance($product, $hidden, '99.000');
        $this->minimum($product, $first, '1.000');

        Livewire::test('pages::inventory.index')
            ->assertSeeHtml('data-test="inventory-row-'.$product->id.'-'.$first->id.'"')
            ->assertSeeHtml('data-test="inventory-row-'.$product->id.'-'.$second->id.'"')
            ->assertDontSee('Restricted Warehouse')
            ->assertDontSee('99.000')
            ->assertSee('0.300')
            ->assertSee('Low stock')
            ->assertDontSeeHtml('data-test="configure-minimum"')
            ->assertDontSeeHtml('data-test="edit-minimum-'.$product->id.'-'.$first->id.'"')
            ->set('warehouseFilter', (string) $hidden->id)
            ->assertSee('No inventory matches your filters.')
            ->assertDontSee('Restricted Warehouse');

        $this->assertDatabaseCount('inventory_balances', 3);
        $this->assertDatabaseCount('inventory_minimums', 1);
    }

    public function test_filters_and_accessible_total_work_together_and_can_be_cleared(): void
    {
        $this->signIn(UserRole::Admin);
        $product = Product::factory()->create(['sku' => 'WIRE-001', 'unit' => UnitOfMeasurement::Kilogram]);
        $other = Product::factory()->create(['sku' => 'BOLT-001']);
        $first = Warehouse::factory()->create();
        $second = Warehouse::factory()->create();
        $this->balance($product, $first, '0.125');
        $this->minimum($product, $first, '1.000');
        $this->balance($product, $second, '2.000');
        $this->balance($other, $first, '3.000');

        Livewire::test('pages::inventory.index')
            ->assertSee('WIRE-001')
            ->assertSee('BOLT-001')
            ->assertSee('2.125')
            ->set('search', 'wire-001')
            ->assertDontSee('BOLT-001')
            ->set('warehouseFilter', (string) $first->id)
            ->assertSeeHtml('data-test="inventory-row-'.$product->id.'-'.$first->id.'"')
            ->assertDontSeeHtml('data-test="inventory-row-'.$product->id.'-'.$second->id.'"')
            ->assertSee('2.125')
            ->set('lowStockOnly', true)
            ->assertSee('Low stock')
            ->call('clearFilters')
            ->assertSet('warehouseFilter', '')
            ->assertSet('search', '')
            ->assertSet('lowStockOnly', false)
            ->assertSee('BOLT-001');
    }

    public function test_minimum_only_pair_appears_in_low_stock_results(): void
    {
        $this->signIn(UserRole::Admin);
        $product = Product::factory()->create(['sku' => 'MIN-ONLY']);
        $warehouse = Warehouse::factory()->create();
        $this->minimum($product, $warehouse, '2.000');

        Livewire::test('pages::inventory.index')
            ->set('lowStockOnly', true)
            ->assertSee('MIN-ONLY')
            ->assertSee('0.000')
            ->assertSee('2.000')
            ->assertSee('Low stock');

        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_pagination_resets_to_first_page_when_search_changes(): void
    {
        $this->signIn(UserRole::Admin);
        $warehouse = Warehouse::factory()->create();

        foreach (range(1, 16) as $number) {
            $product = Product::factory()->create(['sku' => sprintf('STOCK-%03d', $number)]);
            $this->balance($product, $warehouse, '1.000');
        }

        Livewire::test('pages::inventory.index')
            ->assertSee('STOCK-001')
            ->assertSee('STOCK-015')
            ->assertDontSee('STOCK-016')
            ->call('nextPage')
            ->assertSee('STOCK-016')
            ->assertDontSee('STOCK-001')
            ->set('search', 'stock-001')
            ->assertSee('STOCK-001')
            ->assertDontSee('STOCK-016');
    }

    public function test_warehouse_details_link_opens_filtered_inventory(): void
    {
        $this->signIn(UserRole::Admin);
        $product = Product::factory()->create();
        $first = Warehouse::factory()->create();
        $second = Warehouse::factory()->create();
        $this->balance($product, $first, '1.000');
        $this->balance($product, $second, '2.000');

        $this->get(route('warehouses.show', ['warehouseId' => $first->id]))
            ->assertOk()
            ->assertSeeHtml('data-test="warehouse-inventory-link"');

        $this->get(route('inventory.index', ['warehouse' => $first->id]))
            ->assertOk()
            ->assertSeeHtml('data-test="inventory-row-'.$product->id.'-'.$first->id.'"')
            ->assertDontSeeHtml('data-test="inventory-row-'.$product->id.'-'.$second->id.'"')
            ->assertSee('3.000');
    }

    public function test_open_inventory_does_not_keep_data_after_scope_is_revoked(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $product = Product::factory()->create(['sku' => 'REVOKED-001']);
        $warehouse = Warehouse::factory()->create(['name' => 'Previously Assigned Warehouse']);
        $actor->warehouses()->attach($warehouse->id);
        $this->balance($product, $warehouse, '3.000');

        $component = Livewire::test('pages::inventory.index')
            ->assertSee('REVOKED-001')
            ->assertSeeHtml('data-test="configure-minimum"');

        $actor->warehouses()->detach($warehouse->id);

        $component->call('clearFilters')
            ->assertDontSee('REVOKED-001')
            ->assertDontSee('Previously Assigned Warehouse')
            ->assertDontSeeHtml('data-test="configure-minimum"');
    }

    private function signIn(UserRole $role): User
    {
        $actor = User::factory()->create(['role' => $role]);
        $this->actingAsWithValidSession($actor);

        return $actor;
    }

    private function balance(Product $product, Warehouse $warehouse, string $quantity): void
    {
        InventoryBalance::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'quantity' => $quantity,
        ]);
    }

    private function minimum(Product $product, Warehouse $warehouse, string $quantity): void
    {
        InventoryMinimum::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'minimum_quantity' => $quantity,
        ]);
    }
}
