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
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InventoryMinimumUiTest extends TestCase
{
    use RefreshDatabase;

    public static function permittedRoles(): array
    {
        return [
            'administrator' => [UserRole::Admin],
            'assigned manager' => [UserRole::Manager],
        ];
    }

    #[DataProvider('permittedRoles')]
    public function test_permitted_actor_configures_new_minimum_without_creating_a_balance(UserRole $role): void
    {
        $actor = $this->signIn($role);
        $product = Product::factory()->create(['sku' => 'MIN-PART', 'unit' => UnitOfMeasurement::Piece]);
        $warehouse = Warehouse::factory()->create();
        if ($role === UserRole::Manager) {
            $actor->warehouses()->attach($warehouse->id);
        }

        $this->get(route('inventory.index'))->assertOk()->assertSeeHtml('data-test="configure-minimum"');
        $this->get(route('inventory.minimums.select'))->assertOk();

        Livewire::test('pages::inventory.select-minimum')
            ->set('productId', (string) $product->id)
            ->set('warehouseId', (string) $warehouse->id)
            ->call('selectPair')
            ->assertHasNoErrors()
            ->assertRedirect(route('inventory.minimums.edit', $this->pair($product, $warehouse)));

        $this->assertDatabaseCount('inventory_minimums', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->get(route('inventory.minimums.edit', $this->pair($product, $warehouse)))->assertOk();

        Livewire::test('pages::inventory.edit-minimum', $this->pair($product, $warehouse))
            ->assertSet('minimum_quantity', '')
            ->assertDontSeeHtml('data-test="remove-minimum"')
            ->set('minimum_quantity', '2')
            ->call('saveMinimum')
            ->assertHasNoErrors()
            ->assertRedirect(route('inventory.index'));

        $this->assertSame('2.000', InventoryMinimum::query()->sole()->minimum_quantity);
        $this->assertDatabaseCount('inventory_balances', 0);

        Livewire::test('pages::inventory.index')
            ->assertSee('MIN-PART')
            ->assertSee('Low stock')
            ->assertSeeHtml('data-test="edit-minimum-'.$product->id.'-'.$warehouse->id.'"');
    }

    public function test_update_to_zero_and_remove_preserve_existing_stock(): void
    {
        $this->signIn(UserRole::Admin);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $warehouse = Warehouse::factory()->create();
        $balance = InventoryBalance::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'quantity' => '1.125',
        ]);
        $minimum = InventoryMinimum::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'minimum_quantity' => '2.000',
        ]);

        Livewire::test('pages::inventory.edit-minimum', $this->pair($product, $warehouse))
            ->assertSet('minimum_quantity', '2.000')
            ->set('minimum_quantity', '0')
            ->call('saveMinimum')
            ->assertHasNoErrors()
            ->assertRedirect(route('inventory.index'));

        $this->assertSame('0.000', $minimum->refresh()->minimum_quantity);

        Livewire::test('pages::inventory.index')
            ->assertSee('Healthy')
            ->set('lowStockOnly', true)
            ->assertSee('No inventory matches your filters.');

        Livewire::test('pages::inventory.edit-minimum', $this->pair($product, $warehouse))
            ->assertSet('minimum_quantity', '0.000')
            ->assertSeeHtml('data-test="remove-minimum"')
            ->call('removeMinimum')
            ->assertRedirect(route('inventory.index'));

        $this->assertDatabaseCount('inventory_minimums', 0);
        $this->assertSame('1.125', $balance->refresh()->quantity);

        Livewire::test('pages::inventory.index')->assertSee('No minimum');
    }

    public function test_invalid_quantity_is_reported_on_the_form_without_creating_inventory(): void
    {
        $this->signIn(UserRole::Admin);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $warehouse = Warehouse::factory()->create();

        Livewire::test('pages::inventory.edit-minimum', $this->pair($product, $warehouse))
            ->set('minimum_quantity', '0.500')
            ->call('saveMinimum')
            ->assertHasErrors(['minimum_quantity']);

        $this->assertDatabaseCount('inventory_minimums', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_empty_selection_displays_validation_errors(): void
    {
        $this->signIn(UserRole::Admin);
        Warehouse::factory()->create();

        Livewire::test('pages::inventory.select-minimum')
            ->call('selectPair')
            ->assertHasErrors(['productId', 'warehouseId']);

        $this->assertDatabaseCount('inventory_minimums', 0);
    }

    public function test_product_picker_has_bounded_results_and_can_find_later_products(): void
    {
        $this->signIn(UserRole::Admin);
        Warehouse::factory()->create();

        foreach (range(1, 51) as $number) {
            Product::factory()->create(['sku' => sprintf('SELECT-%03d', $number)]);
        }

        Livewire::test('pages::inventory.select-minimum')
            ->assertSee('SELECT-001')
            ->assertDontSee('SELECT-051')
            ->set('productSearch', 'select-051')
            ->assertDontSee('SELECT-001')
            ->assertSee('SELECT-051');
    }

    public static function deniedRoles(): array
    {
        return [
            'operator' => [UserRole::Operator, true],
            'unassigned manager' => [UserRole::Manager, false],
        ];
    }

    #[DataProvider('deniedRoles')]
    public function test_actor_without_configuration_permission_cannot_open_forms(UserRole $role, bool $assigned): void
    {
        $actor = $this->signIn($role);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();
        if ($assigned) {
            $actor->warehouses()->attach($warehouse->id);
        }

        $this->get(route('inventory.minimums.select'))->assertForbidden();
        $this->get(route('inventory.minimums.edit', $this->pair($product, $warehouse)))->assertForbidden();

        Livewire::test('pages::inventory.index')->assertDontSeeHtml('data-test="configure-minimum"');
    }

    public function test_manager_cannot_select_or_directly_open_an_unassigned_warehouse(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $product = Product::factory()->create();
        $assigned = Warehouse::factory()->create(['name' => 'Assigned Warehouse']);
        $hidden = Warehouse::factory()->create(['name' => 'Hidden Warehouse']);
        $actor->warehouses()->attach($assigned->id);

        $this->get(route('inventory.minimums.edit', $this->pair($product, $hidden)))->assertNotFound();

        Livewire::test('pages::inventory.select-minimum')
            ->assertSee('Assigned Warehouse')
            ->assertDontSee('Hidden Warehouse')
            ->set('productId', (string) $product->id)
            ->set('warehouseId', (string) $hidden->id)
            ->call('selectPair')
            ->assertNotFound();

        $this->assertDatabaseCount('inventory_minimums', 0);
    }

    public static function lockedIds(): array
    {
        return [
            'product' => ['productId'],
            'warehouse' => ['warehouseId'],
        ];
    }

    #[DataProvider('lockedIds')]
    public function test_edit_pair_identity_cannot_be_changed_from_client(string $property): void
    {
        $this->signIn(UserRole::Admin);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();

        $component = Livewire::test('pages::inventory.edit-minimum', $this->pair($product, $warehouse));

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $component->set($property, 999999);
    }

    public function test_open_minimum_form_cannot_save_after_manager_is_demoted(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $component = Livewire::test('pages::inventory.edit-minimum', $this->pair($product, $warehouse))
            ->set('minimum_quantity', '3');

        $actor->role = UserRole::Operator;
        $actor->save();
        $this->actingAsWithValidSession($actor->fresh());

        $component->call('saveMinimum')->assertForbidden();

        $this->assertDatabaseCount('inventory_minimums', 0);
    }

    public function test_open_minimum_form_cannot_remove_after_warehouse_assignment_is_revoked(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $other = Warehouse::factory()->create();
        $actor->warehouses()->attach([$warehouse->id, $other->id]);
        $minimum = InventoryMinimum::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'minimum_quantity' => '2.000',
        ]);

        $component = Livewire::test('pages::inventory.edit-minimum', $this->pair($product, $warehouse));
        $actor->warehouses()->detach($warehouse->id);

        $component->call('removeMinimum')->assertNotFound();

        $this->assertSame('2.000', $minimum->refresh()->minimum_quantity);
    }

    private function signIn(UserRole $role): User
    {
        $actor = User::factory()->create(['role' => $role]);
        $this->actingAsWithValidSession($actor);

        return $actor;
    }

    private function pair(Product $product, Warehouse $warehouse): array
    {
        return ['productId' => $product->id, 'warehouseId' => $warehouse->id];
    }
}
