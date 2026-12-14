<?php

namespace Tests\Feature\Warehouses;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WarehouseDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_open_directory_and_forms(): void
    {
        $this->signInAdministrator();
        $warehouse = Warehouse::factory()->create();

        $this->get(route('warehouses.index'))->assertOk();
        $this->get(route('warehouses.create'))->assertOk();
        $this->get(route('warehouses.edit', $warehouse))->assertOk();
        $this->get(route('dashboard'))->assertSee('data-test="administration-warehouses-link"', false);
    }

    public function test_directory_displays_active_and_inactive_warehouses(): void
    {
        $this->signInAdministrator();
        $active = Warehouse::factory()->create(['code' => 'WH-001']);
        $inactive = Warehouse::factory()->inactive()->create(['code' => 'WH-002']);

        Livewire::test('pages::warehouses.index')
            ->assertOk()
            ->assertSee([$active->code, $active->name, $active->address])
            ->assertSee([$inactive->code, $inactive->name, $inactive->address])
            ->assertSee('Active')
            ->assertSee('Inactive');
    }

    public function test_directory_displays_empty_state(): void
    {
        $this->signInAdministrator();

        Livewire::test('pages::warehouses.index')
            ->assertSee('No warehouses found');
    }

    public function test_directory_paginates_warehouses_in_code_order(): void
    {
        $this->signInAdministrator();

        foreach (range(16, 1) as $number) {
            Warehouse::factory()->create(['code' => sprintf('DEPOT-%03d', $number)]);
        }

        $component = Livewire::test('pages::warehouses.index')
            ->assertSeeInOrder(['DEPOT-001', 'DEPOT-002', 'DEPOT-015'])
            ->assertDontSee('DEPOT-016');

        $component->call('nextPage')
            ->assertSee('DEPOT-016')
            ->assertDontSee('DEPOT-001');
    }

    public function test_administrator_can_create_warehouse_through_form(): void
    {
        $this->signInAdministrator();

        Livewire::test('pages::warehouses.create')
            ->set('code', ' wh-001 ')
            ->set('name', 'Main Warehouse')
            ->set('address', 'Industrial Road 10')
            ->call('createWarehouse')
            ->assertHasNoErrors()
            ->assertRedirect(route('warehouses.index'));

        $this->assertDatabaseHas('warehouses', [
            'code' => 'WH-001',
            'name' => 'Main Warehouse',
            'address' => 'Industrial Road 10',
            'is_active' => true,
        ]);
    }

    public function test_creation_form_displays_validation_errors(): void
    {
        $this->signInAdministrator();

        Livewire::test('pages::warehouses.create')
            ->set('code', 'WH_001')
            ->call('createWarehouse')
            ->assertHasErrors(['code', 'name', 'address']);

        $this->assertDatabaseCount('warehouses', 0);
    }

    public function test_creation_form_rejects_duplicate_inactive_warehouse_code(): void
    {
        $this->signInAdministrator();
        Warehouse::factory()->inactive()->create(['code' => 'WH-001']);

        Livewire::test('pages::warehouses.create')
            ->set('code', ' wh-001 ')
            ->set('name', 'Second Warehouse')
            ->set('address', 'New Address')
            ->call('createWarehouse')
            ->assertHasErrors(['code']);

        $this->assertDatabaseCount('warehouses', 1);
    }

    public function test_administrator_can_edit_warehouse_without_changing_identity_or_status(): void
    {
        $this->signInAdministrator();
        $warehouse = Warehouse::factory()->inactive()->create();

        Livewire::test('pages::warehouses.edit', ['warehouse' => $warehouse])
            ->assertSee($warehouse->code)
            ->assertSet('name', $warehouse->name)
            ->assertSet('address', $warehouse->address)
            ->set('name', 'Updated Warehouse')
            ->set('address', 'Updated Address')
            ->call('updateWarehouse')
            ->assertHasNoErrors()
            ->assertRedirect(route('warehouses.index'));

        $this->assertDatabaseHas('warehouses', [
            'id' => $warehouse->id,
            'code' => $warehouse->code,
            'name' => 'Updated Warehouse',
            'address' => 'Updated Address',
            'is_active' => false,
        ]);
    }

    public function test_edit_form_displays_validation_errors(): void
    {
        $this->signInAdministrator();
        $warehouse = Warehouse::factory()->create();

        Livewire::test('pages::warehouses.edit', ['warehouse' => $warehouse])
            ->set('address', '')
            ->call('updateWarehouse')
            ->assertHasErrors(['address']);

        $this->assertSame($warehouse->address, $warehouse->fresh()->address);
    }

    public function test_edit_form_rejects_tampering_with_warehouse_id(): void
    {
        $this->signInAdministrator();
        $warehouse = Warehouse::factory()->create();
        $other = Warehouse::factory()->create();
        $component = Livewire::test('pages::warehouses.edit', ['warehouse' => $warehouse]);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $component->set('warehouseId', $other->id);
    }

    public function test_administrator_can_change_warehouse_status_from_directory(): void
    {
        $this->signInAdministrator();
        $warehouse = Warehouse::factory()->create();

        $component = Livewire::test('pages::warehouses.index')
            ->call('deactivateWarehouse', $warehouse->id)
            ->assertHasNoErrors()
            ->assertSee('Inactive');

        $this->assertFalse($warehouse->fresh()->is_active);

        $component->call('reactivateWarehouse', $warehouse->id)
            ->assertHasNoErrors()
            ->assertSee('Active');

        $this->assertTrue($warehouse->fresh()->is_active);
    }

    public static function directoryPages(): array
    {
        return [
            'index' => ['index'],
            'create' => ['create'],
            'edit' => ['edit'],
        ];
    }

    #[DataProvider('directoryPages')]
    public function test_guest_cannot_access_warehouse_pages(string $page): void
    {
        $warehouse = Warehouse::factory()->create();
        $parameters = $page === 'edit' ? [$warehouse] : [];

        $this->get(route('warehouses.'.$page, $parameters))
            ->assertRedirect(route('login'));
    }

    public static function unauthorizedPages(): array
    {
        $cases = [];

        foreach (['index', 'create', 'edit'] as $page) {
            foreach ([
                'manager' => [UserRole::Manager, true, true],
                'operator' => [UserRole::Operator, true, true],
                'inactive admin' => [UserRole::Admin, false, true],
                'unverified admin' => [UserRole::Admin, true, false],
            ] as $label => [$role, $active, $verified]) {
                if ($page === 'index' && $active && $verified) {
                    continue;
                }
                $cases[$page.' '.$label] = [$page, $role, $active, $verified];
            }
        }

        return $cases;
    }

    #[DataProvider('unauthorizedPages')]
    public function test_ineligible_actor_cannot_open_warehouse_component(
        string $page,
        UserRole $role,
        bool $active,
        bool $verified,
    ): void {
        $actor = User::factory()->create([
            'role' => $role,
            'is_active' => $active,
            'email_verified_at' => $verified ? now() : null,
        ]);
        $warehouse = Warehouse::factory()->create();
        $this->actingAsWithValidSession($actor);

        Livewire::test('pages::warehouses.'.$page, $page === 'edit' ? ['warehouse' => $warehouse] : [])
            ->assertForbidden();
    }

    #[DataProvider('directoryPages')]
    public function test_manager_can_read_directory_but_cannot_open_management_forms(string $page): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $warehouse = Warehouse::factory()->create();
        $this->actingAsWithValidSession($actor);
        $parameters = $page === 'edit' ? [$warehouse] : [];

        $this->get(route('warehouses.'.$page, $parameters))->assertStatus($page === 'index' ? 200 : 403);
    }

    public function test_manager_cannot_see_warehouse_administration_navigation(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $this->actingAsWithValidSession($actor);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('data-test="administration-warehouses-link"', false);
    }

    public static function managementOperations(): array
    {
        return [
            'create' => ['create', 'createWarehouse'],
            'edit' => ['edit', 'updateWarehouse'],
            'deactivate' => ['index', 'deactivateWarehouse'],
            'reactivate' => ['index', 'reactivateWarehouse'],
        ];
    }

    #[DataProvider('managementOperations')]
    public function test_open_component_cannot_mutate_warehouses_after_administrator_is_demoted(
        string $page,
        string $action,
    ): void {
        $actor = $this->signInAdministrator();
        $warehouse = Warehouse::factory()->create(['is_active' => $action !== 'reactivateWarehouse']);
        $original = $warehouse->fresh()->getAttributes();
        $component = Livewire::test('pages::warehouses.'.$page, $page === 'edit' ? ['warehouse' => $warehouse] : []);

        if ($page === 'create') {
            $component->set('code', 'NEW-DEPOT')->set('name', 'New Depot')->set('address', 'New Address');
        } elseif ($page === 'edit') {
            $component->set('name', 'New Name');
        }

        $actor->role = UserRole::Manager;
        $actor->save();
        $this->actingAsWithValidSession($actor->fresh());

        if ($page === 'index') {
            $component->call($action, $warehouse->id)->assertForbidden();
        } else {
            $component->call($action)->assertForbidden();
        }

        $this->assertDatabaseCount('warehouses', 1);
        $this->assertSame($original, $warehouse->fresh()->getAttributes());
    }

    private function signInAdministrator(): User
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAsWithValidSession($actor);

        return $actor;
    }
}
