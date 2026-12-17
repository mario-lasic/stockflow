<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\SetInventoryMinimum;
use App\Enums\UnitOfMeasurement;
use App\Enums\UserRole;
use App\Models\InventoryBalance;
use App\Models\InventoryMinimum;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SetInventoryMinimumTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_configures_a_minimum_for_a_pair_without_a_balance(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $warehouse = Warehouse::factory()->create();

        $this->assertTrue(Gate::forUser($actor)->allows('configureMinimumStock', $warehouse));
        app(SetInventoryMinimum::class)->handle($actor, $product, $warehouse, '2.5');

        $minimum = InventoryMinimum::query()->sole();
        $this->assertSame($product->id, $minimum->product_id);
        $this->assertSame($warehouse->id, $minimum->warehouse_id);
        $this->assertSame('2.500', $minimum->minimum_quantity);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_assigned_manager_can_update_a_minimum_without_changing_stock_or_other_pairs(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $warehouse = Warehouse::factory()->create();
        $otherWarehouse = Warehouse::factory()->create();
        $warehouse->users()->attach($actor->id);
        $balance = InventoryBalance::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'quantity' => '1.125',
        ]);
        $minimum = InventoryMinimum::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'minimum_quantity' => '1.000',
        ]);
        $otherMinimum = InventoryMinimum::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $otherWarehouse->id,
            'minimum_quantity' => '3.000',
        ]);

        $this->assertTrue(Gate::forUser($actor)->allows('configureMinimumStock', $warehouse));
        app(SetInventoryMinimum::class)->handle($actor, $product, $warehouse, '4.125');

        $this->assertSame('4.125', $minimum->refresh()->minimum_quantity);
        $this->assertSame('3.000', $otherMinimum->refresh()->minimum_quantity);
        $this->assertSame('1.125', $balance->refresh()->quantity);
        $this->assertDatabaseCount('inventory_minimums', 2);
        $this->assertDatabaseCount('inventory_balances', 1);
    }

    public function test_explicit_zero_is_preserved_and_null_removes_only_the_minimum(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $warehouse = Warehouse::factory()->create();
        $action = app(SetInventoryMinimum::class);

        $action->handle($actor, $product, $warehouse, '0');
        $this->assertSame('0.000', InventoryMinimum::query()->sole()->minimum_quantity);
        $this->assertDatabaseCount('inventory_balances', 0);

        $action->handle($actor, $product, $warehouse, '2.000');
        $this->assertSame('2.000', InventoryMinimum::query()->sole()->minimum_quantity);
        $action->handle($actor, $product, $warehouse, null);
        $action->handle($actor, $product, $warehouse, null);

        $this->assertDatabaseCount('inventory_minimums', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_removing_minimum_does_not_remove_existing_balance(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $balance = InventoryBalance::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'quantity' => '7.000',
        ]);
        InventoryMinimum::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
        ]);

        app(SetInventoryMinimum::class)->handle($actor, $product, $warehouse, null);

        $this->assertDatabaseCount('inventory_minimums', 0);
        $this->assertSame('7.000', $balance->refresh()->quantity);
        $this->assertDatabaseCount('inventory_balances', 1);
    }

    public static function invalidQuantities(): array
    {
        return [
            'negative' => ['-0.1', UnitOfMeasurement::Kilogram],
            'fourth decimal' => ['0.0001', UnitOfMeasurement::Kilogram],
            'excess precision with zero' => ['1.2500', UnitOfMeasurement::Kilogram],
            'fractional pieces' => ['1.001', UnitOfMeasurement::Piece],
            'overflow' => ['1000000000000', UnitOfMeasurement::Kilogram],
            'invalid syntax' => ['NaN', UnitOfMeasurement::Kilogram],
            'empty string' => ['', UnitOfMeasurement::Kilogram],
        ];
    }

    #[DataProvider('invalidQuantities')]
    public function test_invalid_minimum_is_rejected_before_persistence(string $quantity, UnitOfMeasurement $unit): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create(['unit' => $unit]);
        $warehouse = Warehouse::factory()->create();
        $minimum = InventoryMinimum::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'minimum_quantity' => '3.000',
        ]);

        try {
            app(SetInventoryMinimum::class)->handle($actor, $product, $warehouse, $quantity);

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('minimum_quantity', $exception->errors());
        }

        $this->assertSame('3.000', $minimum->refresh()->minimum_quantity);
        $this->assertDatabaseCount('inventory_minimums', 1);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_validation_uses_current_persisted_product_unit(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $warehouse = Warehouse::factory()->create();
        DB::table('products')->where('id', $product->id)->update(['unit' => UnitOfMeasurement::Piece->value]);

        try {
            app(SetInventoryMinimum::class)->handle($actor, $product, $warehouse, '0.500');

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('minimum_quantity', $exception->errors());
        }

        $this->assertDatabaseCount('inventory_minimums', 0);
    }

    public static function deniedActors(): array
    {
        return [
            'unassigned manager' => [UserRole::Manager, false, []],
            'assigned operator' => [UserRole::Operator, true, []],
            'unassigned operator' => [UserRole::Operator, false, []],
            'inactive admin' => [UserRole::Admin, false, ['is_active' => false]],
            'unverified admin' => [UserRole::Admin, false, ['email_verified_at' => null]],
            'inactive assigned manager' => [UserRole::Manager, true, ['is_active' => false]],
            'unverified assigned manager' => [UserRole::Manager, true, ['email_verified_at' => null]],
        ];
    }

    #[DataProvider('deniedActors')]
    public function test_unauthorized_user_cannot_configure_minimum(UserRole $role, bool $assigned, array $overrides): void
    {
        $actor = User::factory()->create(['role' => $role, ...$overrides]);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();
        if ($assigned) {
            $warehouse->users()->attach($actor->id);
        }

        $this->assertFalse(Gate::forUser($actor)->allows('configureMinimumStock', $warehouse));

        try {
            app(SetInventoryMinimum::class)->handle($actor, $product, $warehouse, '2');

            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('inventory_minimums', 0);
            $this->assertDatabaseCount('inventory_balances', 0);
        }
    }

    public function test_unauthorized_removal_is_denied_even_if_minimum_is_missing(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Operator]);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $warehouse->users()->attach($actor->id);

        $this->expectException(AuthorizationException::class);

        app(SetInventoryMinimum::class)->handle($actor, $product, $warehouse, null);
    }

    public function test_manager_cannot_remove_minimum_after_assignment_is_revoked(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $warehouse->users()->attach($actor->id);
        $action = app(SetInventoryMinimum::class);
        $action->handle($actor, $product, $warehouse, '2');
        $warehouse->users()->detach($actor->id);

        try {
            $action->handle($actor, $product, $warehouse, null);

            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertSame('2.000', InventoryMinimum::query()->sole()->minimum_quantity);
        }
    }

    public function test_stale_manager_instance_cannot_configure_minimum_after_role_change(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $warehouse->users()->attach($actor->id);
        DB::table('users')->where('id', $actor->id)->update(['role' => UserRole::Operator->value]);

        $this->assertFalse(Gate::forUser($actor)->allows('configureMinimumStock', $warehouse));
        $this->expectException(AuthorizationException::class);

        app(SetInventoryMinimum::class)->handle($actor, $product, $warehouse, '2');
    }
}
