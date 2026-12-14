<?php

namespace Tests\Feature\Warehouses;

use App\Actions\Warehouses\RemoveWarehouseAssignment;
use App\Enums\UserRole;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WarehouseAccessTest extends TestCase
{
    use RefreshDatabase;

    public static function operationalRoles(): array
    {
        return ['manager' => [UserRole::Manager], 'operator' => [UserRole::Operator]];
    }

    #[DataProvider('operationalRoles')]
    public function test_operational_user_sees_only_assigned_warehouses(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $a = Warehouse::factory()->create(['code' => 'DEPOT-A']);
        $b = Warehouse::factory()->inactive()->create(['code' => 'DEPOT-B']);
        $c = Warehouse::factory()->create(['code' => 'DEPOT-C']);
        $actor->warehouses()->attach([$a->id, $b->id]);
        $this->actingAsWithValidSession($actor);

        $this->get(route('warehouses.index'))->assertOk();
        $this->get(route('dashboard'))->assertSee('data-test="assigned-warehouses-link"', false)
            ->assertDontSee('data-test="administration-warehouses-link"', false);
        Livewire::test('pages::warehouses.index')
            ->assertSeeInOrder([$a->code, $b->code])
            ->assertDontSee($c->code)
            ->assertSee('2 warehouses')
            ->assertDontSee('Create warehouse');
    }

    #[DataProvider('operationalRoles')]
    public function test_unassigned_user_has_empty_scope(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $warehouse = Warehouse::factory()->create(['code' => 'PRIVATE-DEPOT']);
        $this->actingAsWithValidSession($actor);

        Livewire::test('pages::warehouses.index')
            ->assertOk()
            ->assertSee('No warehouses are assigned to your account.')
            ->assertDontSee($warehouse->code);
    }

    public function test_pagination_applies_scope_before_counting(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        foreach (range(1, 16) as $number) {
            $warehouse = Warehouse::factory()->create(['code' => sprintf('DEPOT-%03d', $number)]);
            $actor->warehouses()->attach($warehouse->id);
        }
        Warehouse::factory()->create(['code' => 'AAA-PRIVATE']);
        $this->actingAsWithValidSession($actor);

        $component = Livewire::test('pages::warehouses.index')
            ->assertSee('16 warehouses')
            ->assertSee('DEPOT-001')
            ->assertSee('DEPOT-015')
            ->assertDontSee('DEPOT-016')
            ->assertDontSee('AAA-PRIVATE');
        $component->call('nextPage')->assertSee('DEPOT-016')->assertDontSee('DEPOT-001');
    }

    #[DataProvider('operationalRoles')]
    public function test_direct_detail_and_selection_are_scoped(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $a = Warehouse::factory()->create(['code' => 'DEPOT-A']);
        $b = Warehouse::factory()->create(['code' => 'DEPOT-B']);
        $actor->warehouses()->attach($a->id);
        $this->actingAsWithValidSession($actor);

        $this->get(route('warehouses.show', ['warehouseId' => $a->id]))->assertOk()->assertSee($a->code);
        $this->get(route('warehouses.show', ['warehouseId' => $b->id]))->assertNotFound();
        Livewire::test('pages::warehouses.index')->call('selectWarehouse', $a->id)
            ->assertRedirect(route('warehouses.show', ['warehouseId' => $a->id]));
        Livewire::test('pages::warehouses.index')->call('selectWarehouse', $b->id)->assertStatus(404);
    }

    public function test_admin_can_view_unassigned_warehouse_details(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $warehouse = Warehouse::factory()->inactive()->create();
        $this->actingAsWithValidSession($actor);

        $this->get(route('warehouses.show', ['warehouseId' => $warehouse->id]))->assertOk()->assertSee($warehouse->code);
    }

    public function test_removal_revokes_open_directory_and_detail_on_next_request(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $a = Warehouse::factory()->create(['code' => 'DEPOT-A']);
        $b = Warehouse::factory()->create(['code' => 'DEPOT-B']);
        $actor->warehouses()->attach([$a->id, $b->id]);
        $this->actingAsWithValidSession($actor);
        $directory = Livewire::test('pages::warehouses.index')->assertSee($a->code);
        $detail = Livewire::test('pages::warehouses.show', ['warehouseId' => $a->id])->assertSee($a->code);

        (new RemoveWarehouseAssignment)->handle($admin, $actor, $a);

        $directory->call('$refresh')->assertDontSee($a->code)->assertSee($b->code);
        $directory->call('selectWarehouse', $a->id)->assertStatus(404);
        $detail->call('$refresh')->assertStatus(404);
        $this->get(route('warehouses.show', ['warehouseId' => $a->id]))->assertNotFound();
        $this->get(route('warehouses.show', ['warehouseId' => $b->id]))->assertOk();
    }

    #[DataProvider('operationalRoles')]
    public function test_assigned_user_cannot_mutate_warehouse_from_directory(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $this->actingAsWithValidSession($actor);

        Livewire::test('pages::warehouses.index')->call('deactivateWarehouse', $warehouse->id)->assertForbidden();
        $this->assertTrue($warehouse->fresh()->is_active);
    }

    public function test_administrator_manages_individual_assignments_from_user_directory(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $manager = User::factory()->create(['role' => UserRole::Manager]);
        $operator = User::factory()->create(['role' => UserRole::Operator]);
        $a = Warehouse::factory()->create(['code' => 'DEPOT-A']);
        $b = Warehouse::factory()->create(['code' => 'DEPOT-B']);
        $this->actingAsWithValidSession($admin);
        $route = route('users.warehouses', ['userId' => $manager->id]);
        $this->get(route('users.index'))->assertSee($route);
        $this->get($route)->assertOk();

        $component = Livewire::test('pages::users.warehouses', ['userId' => $manager->id]);
        $component->call('assignWarehouse', $a->id)->assertHasNoErrors();
        $component->call('assignWarehouse', $b->id)->assertHasNoErrors();
        Livewire::test('pages::users.warehouses', ['userId' => $operator->id])
            ->call('assignWarehouse', $a->id)->assertHasNoErrors();
        $this->assertDatabaseCount('user_warehouse', 3);

        $component->call('removeWarehouseAssignment', $a->id)->assertHasNoErrors();
        $this->assertDatabaseMissing('user_warehouse', ['user_id' => $manager->id, 'warehouse_id' => $a->id]);
        $this->assertDatabaseHas('user_warehouse', ['user_id' => $manager->id, 'warehouse_id' => $b->id]);
        $this->assertDatabaseHas('user_warehouse', ['user_id' => $operator->id, 'warehouse_id' => $a->id]);
    }

    #[DataProvider('operationalRoles')]
    public function test_operational_user_cannot_access_assignment_screen(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $this->actingAsWithValidSession($actor);

        $this->get(route('users.warehouses', ['userId' => $actor->id]))->assertForbidden();
        Livewire::test('pages::users.warehouses', ['userId' => $actor->id])->assertForbidden();
    }

    public function test_demoted_administrator_cannot_use_open_assignment_screen(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $target = User::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $this->actingAsWithValidSession($admin);
        $component = Livewire::test('pages::users.warehouses', ['userId' => $target->id]);
        $admin->role = UserRole::Manager;
        $admin->save();
        $this->actingAsWithValidSession($admin->fresh());

        $component->call('assignWarehouse', $warehouse->id)->assertForbidden();
        $this->assertDatabaseCount('user_warehouse', 0);
    }

    public function test_assignment_target_id_is_locked(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $target = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAsWithValidSession($admin);
        $component = Livewire::test('pages::users.warehouses', ['userId' => $target->id]);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set('userId', $other->id);
    }

    public function test_warehouse_detail_id_is_locked(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $a = Warehouse::factory()->create();
        $b = Warehouse::factory()->create();
        $this->actingAsWithValidSession($admin);
        $component = Livewire::test('pages::warehouses.show', ['warehouseId' => $a->id]);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set('warehouseId', $b->id);
    }

    public function test_guest_cannot_access_new_routes(): void
    {
        $warehouse = Warehouse::factory()->create();
        $target = User::factory()->create();

        $this->get(route('warehouses.show', ['warehouseId' => $warehouse->id]))->assertRedirect(route('login'));
        $this->get(route('users.warehouses', ['userId' => $target->id]))->assertRedirect(route('login'));
    }
}
