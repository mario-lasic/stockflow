<?php

namespace Tests\Feature\Inventory;

use App\Enums\UnitOfMeasurement;
use App\Enums\UserRole;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Queries\Inventory\GetInventoryQuantity;
use App\ValueObjects\Quantity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InventoryQuantityTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_reads_zero_for_two_missing_pairs_without_creating_rows(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $firstWarehouse = Warehouse::factory()->create();
        $secondWarehouse = Warehouse::factory()->create();
        $query = app(GetInventoryQuantity::class);

        $first = $query->handle($actor, $product, $firstWarehouse);
        $second = $query->handle($actor, $product, $secondWarehouse);

        $this->assertInstanceOf(Quantity::class, $first);
        $this->assertSame('0.000', $first->toDecimal());
        $this->assertSame('0.000', $second->toDecimal());
        $this->assertSame('0.125', $first->add(Quantity::fromString('0.125', UnitOfMeasurement::Kilogram))->toDecimal());
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_quantity_is_read_for_the_requested_pair_only(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $otherProduct = Product::factory()->create(['unit' => UnitOfMeasurement::Kilogram]);
        $warehouse = Warehouse::factory()->create();
        $otherWarehouse = Warehouse::factory()->create();
        InventoryBalance::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'quantity' => '0.125',
        ]);
        InventoryBalance::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $otherWarehouse->id,
            'quantity' => '999999999999.999',
        ]);
        InventoryBalance::factory()->create([
            'product_id' => $otherProduct->id,
            'warehouse_id' => $warehouse->id,
            'quantity' => '1.000',
        ]);
        $query = app(GetInventoryQuantity::class);

        $this->assertSame('0.125', $query->handle($actor, $product, $warehouse)->toDecimal());
        $this->assertSame('999999999999.999', $query->handle($actor, $product, $otherWarehouse)->toDecimal());
        $this->assertSame('1.000', $query->handle($actor, $otherProduct, $warehouse)->toDecimal());
        $this->assertSame('0.000', $query->handle($actor, $otherProduct, $otherWarehouse)->toDecimal());
        $this->assertDatabaseCount('inventory_balances', 3);
    }

    public static function assignedRoles(): array
    {
        return [
            'manager' => [UserRole::Manager],
            'operator' => [UserRole::Operator],
        ];
    }

    #[DataProvider('assignedRoles')]
    public function test_assigned_user_can_read_quantity(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $product = Product::factory()->create(['unit' => UnitOfMeasurement::Piece]);
        $warehouse = Warehouse::factory()->create();
        $warehouse->users()->attach($actor->id);
        InventoryBalance::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'quantity' => '3.000',
        ]);

        $quantity = app(GetInventoryQuantity::class)->handle($actor, $product, $warehouse);

        $this->assertSame('3.000', $quantity->toDecimal());
        $this->assertSame('4.000', $quantity->add(Quantity::fromString('1', UnitOfMeasurement::Piece))->toDecimal());
    }

    #[DataProvider('assignedRoles')]
    public function test_user_cannot_read_missing_pair_in_unassigned_warehouse(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();

        $this->expectException(AuthorizationException::class);

        app(GetInventoryQuantity::class)->handle($actor, $product, $warehouse);
    }

    #[DataProvider('assignedRoles')]
    public function test_user_cannot_read_balance_after_assignment_is_removed(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $warehouse->users()->attach($actor->id);
        InventoryBalance::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'quantity' => '3.000',
        ]);
        $query = app(GetInventoryQuantity::class);
        $this->assertSame('3.000', $query->handle($actor, $product, $warehouse)->toDecimal());
        $warehouse->users()->detach($actor->id);

        $this->expectException(AuthorizationException::class);

        $query->handle($actor, $product, $warehouse);
    }

    public static function ineligibleActorStates(): array
    {
        return [
            'inactive administrator' => [UserRole::Admin, ['is_active' => false]],
            'unverified administrator' => [UserRole::Admin, ['email_verified_at' => null]],
            'inactive assigned manager' => [UserRole::Manager, ['is_active' => false]],
            'unverified assigned operator' => [UserRole::Operator, ['email_verified_at' => null]],
        ];
    }

    #[DataProvider('ineligibleActorStates')]
    public function test_ineligible_user_cannot_read_inventory_even_with_assignment(UserRole $role, array $overrides): void
    {
        $actor = User::factory()->create(['role' => $role, ...$overrides]);
        $product = Product::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $warehouse->users()->attach($actor->id);

        $this->expectException(AuthorizationException::class);

        app(GetInventoryQuantity::class)->handle($actor, $product, $warehouse);
    }
}
