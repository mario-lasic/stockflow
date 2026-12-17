<?php

namespace Tests\Feature\Suppliers;

use App\Enums\UserRole;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupplierDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public static function permissions(): array
    {
        $cases = [];

        foreach ([UserRole::Admin, UserRole::Manager, UserRole::Operator] as $role) {
            foreach (['suppliers.index', 'suppliers.show', 'suppliers.create', 'suppliers.edit'] as $page) {
                $status = match ($page) {
                    'suppliers.create', 'suppliers.edit' => $role === UserRole::Operator ? 403 : 200,
                    default => 200,
                };
                $cases[$role->value.' '.$page] = [$role, $page, $status];
            }
        }

        return $cases;
    }

    #[DataProvider('permissions')]
    public function test_supplier_route_permissions(UserRole $role, string $page, int $status): void
    {
        $supplier = Supplier::factory()->create();
        $this->signIn($role);

        $parameters = match ($page) {
            'suppliers.show', 'suppliers.edit' => [$supplier],
            default => [],
        };

        $this->get(route($page, $parameters))->assertStatus($status);
    }

    public function test_guest_cannot_open_supplier_directory(): void
    {
        $this->get(route('suppliers.index'))->assertRedirect(route('login'));
    }

    public function test_supplier_directory_is_shared_across_warehouse_assignments(): void
    {
        $supplier = Supplier::factory()->create([
            'name' => 'Shared Industrial Supplier',
            'address' => 'Shared Industrial Address',
        ]);
        $warehouses = Warehouse::factory()->count(2)->create();
        $first = User::factory()->create(['role' => UserRole::Operator]);
        $second = User::factory()->create(['role' => UserRole::Operator]);
        $first->warehouses()->attach($warehouses[0]);
        $second->warehouses()->attach($warehouses[1]);

        foreach ([$first, $second] as $actor) {
            $this->actingAsWithValidSession($actor);
            $this->get(route('suppliers.index'))->assertOk()->assertSee('Shared Industrial Supplier');
            $this->get(route('suppliers.show', $supplier))->assertOk()->assertSee('Shared Industrial Address');
        }

        $this->assertDatabaseCount('suppliers', 1);
    }

    public function test_operator_without_warehouse_assignment_can_read_but_not_see_edit_controls(): void
    {
        $this->signIn(UserRole::Operator);
        $supplier = Supplier::factory()->create();

        Livewire::test('pages::suppliers.index')
            ->assertSee($supplier->name)
            ->assertDontSeeHtml('data-test="create-supplier"')
            ->assertDontSeeHtml('data-test="edit-supplier-'.$supplier->id.'"');
    }

    public function test_empty_directory_is_rendered(): void
    {
        $this->signIn(UserRole::Admin);

        Livewire::test('pages::suppliers.index')->assertSee('No suppliers found');
    }

    public static function editors(): array
    {
        return [
            'administrator' => [UserRole::Admin],
            'manager' => [UserRole::Manager],
        ];
    }

    #[DataProvider('editors')]
    public function test_catalog_editor_can_create_and_update_supplier_from_forms(UserRole $role): void
    {
        $this->signIn($role);

        Livewire::test('pages::suppliers.create')
            ->set('name', 'Industrial Supplier')
            ->set('contact_name', 'Alex Smith')
            ->set('email', 'orders@example.test')
            ->set('phone', '+385 35 123 456')
            ->set('address', 'Industrial Street 12')
            ->call('createSupplier')
            ->assertHasNoErrors()
            ->assertRedirect(route('suppliers.index'));

        $supplier = Supplier::query()->sole();

        $this->assertDatabaseHas('suppliers', [
            'id' => $supplier->id,
            'name' => 'Industrial Supplier',
            'contact_name' => 'Alex Smith',
            'email' => 'orders@example.test',
            'phone' => '+385 35 123 456',
            'address' => 'Industrial Street 12',
            'is_active' => true,
        ]);

        Livewire::test('pages::suppliers.edit', ['supplier' => $supplier])
            ->assertSet('name', 'Industrial Supplier')
            ->assertSet('contact_name', 'Alex Smith')
            ->assertSet('email', 'orders@example.test')
            ->assertSet('phone', '+385 35 123 456')
            ->assertSet('address', 'Industrial Street 12')
            ->set('name', 'Updated Supplier')
            ->set('contact_name', '')
            ->set('email', '')
            ->set('phone', '')
            ->set('address', '')
            ->call('updateSupplier')
            ->assertHasNoErrors()
            ->assertRedirect(route('suppliers.index'));

        $this->assertDatabaseHas('suppliers', [
            'id' => $supplier->id,
            'name' => 'Updated Supplier',
            'contact_name' => null,
            'email' => null,
            'phone' => null,
            'address' => null,
            'is_active' => true,
        ]);
        $this->assertDatabaseCount('suppliers', 1);
    }

    public function test_supplier_form_displays_validation_errors_without_persisting(): void
    {
        $this->signIn(UserRole::Admin);

        Livewire::test('pages::suppliers.create')
            ->set('email', 'not-an-email')
            ->set('phone', str_repeat('1', 51))
            ->call('createSupplier')
            ->assertHasErrors(['name', 'email', 'phone']);

        $this->assertDatabaseCount('suppliers', 0);
    }

    public function test_supplier_edit_target_is_locked(): void
    {
        $this->signIn(UserRole::Admin);
        $supplier = Supplier::factory()->create();
        $other = Supplier::factory()->create();
        $component = Livewire::test('pages::suppliers.edit', ['supplier' => $supplier]);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $component->set('supplierId', $other->id);
    }

    public function test_open_supplier_edit_form_cannot_save_after_manager_is_demoted(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $supplier = Supplier::factory()->create();
        $original = $supplier->fresh()->getAttributes();
        $component = Livewire::test('pages::suppliers.edit', ['supplier' => $supplier])->set('name', 'Unauthorized change');

        $actor->role = UserRole::Operator;
        $actor->save();
        $this->actingAsWithValidSession($actor->fresh());

        $component->call('updateSupplier')->assertForbidden();
        $this->assertSame($original, $supplier->fresh()->getAttributes());
    }

    public function test_open_supplier_create_form_cannot_save_after_manager_is_demoted(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $component = Livewire::test('pages::suppliers.create')->set('name', 'Unauthorized supplier');

        $actor->role = UserRole::Operator;
        $actor->save();
        $this->actingAsWithValidSession($actor->fresh());

        $component->call('createSupplier')->assertForbidden();
        $this->assertDatabaseCount('suppliers', 0);
    }

    public static function searchTerms(): array
    {
        return [
            'name' => ['precision industrial'],
            'contact' => ['alex smith'],
            'email' => ['orders@example.test'],
        ];
    }

    #[DataProvider('searchTerms')]
    public function test_search_matches_supplier_contact_information_case_insensitively(string $term): void
    {
        $this->signIn(UserRole::Operator);
        Supplier::factory()->create([
            'name' => 'Precision Industrial',
            'contact_name' => 'Alex Smith',
            'email' => 'orders@example.test',
        ]);
        Supplier::factory()->create([
            'name' => 'Unrelated Supplier',
            'contact_name' => 'Jamie Morgan',
            'email' => 'other@example.test',
        ]);

        Livewire::test('pages::suppliers.index')
            ->set('search', ' '.$term.' ')
            ->assertSee('Precision Industrial')
            ->assertDontSee('Unrelated Supplier');
    }

    public function test_status_filter_and_clear_filters(): void
    {
        $this->signIn(UserRole::Operator);
        Supplier::factory()->create(['name' => 'Available Supplier', 'is_active' => true]);
        Supplier::factory()->create(['name' => 'Retired Supplier', 'is_active' => false]);

        Livewire::test('pages::suppliers.index')
            ->assertSee('Available Supplier')
            ->assertSee('Retired Supplier')
            ->set('statusFilter', 'active')
            ->assertSee('Available Supplier')
            ->assertDontSee('Retired Supplier')
            ->set('statusFilter', 'archived')
            ->assertSee('Retired Supplier')
            ->assertDontSee('Available Supplier')
            ->set('search', 'does not exist')
            ->assertSee('No suppliers match your filters.')
            ->call('clearFilters')
            ->assertSet('search', '')
            ->assertSet('statusFilter', 'all')
            ->assertSee('Available Supplier')
            ->assertSee('Retired Supplier');
    }

    public function test_search_across_pages_resets_pagination(): void
    {
        $this->signIn(UserRole::Operator);

        foreach (range(1, 16) as $number) {
            Supplier::factory()->create(['name' => sprintf('SUPPLIER-%03d', $number)]);
        }

        Livewire::test('pages::suppliers.index')
            ->assertSee('SUPPLIER-001')
            ->assertSee('SUPPLIER-015')
            ->assertDontSee('SUPPLIER-016')
            ->call('nextPage')
            ->assertSee('SUPPLIER-016')
            ->assertDontSee('SUPPLIER-001')
            ->set('search', 'supplier-001')
            ->assertSee('SUPPLIER-001')
            ->assertDontSee('SUPPLIER-016');
    }

    public function test_search_treats_sql_wildcards_as_literal_characters(): void
    {
        $this->signIn(UserRole::Operator);
        Supplier::factory()->create(['name' => '50% Parts']);
        Supplier::factory()->create(['name' => '500 Parts']);

        Livewire::test('pages::suppliers.index')
            ->set('search', '50%')
            ->assertSee('50% Parts')
            ->assertDontSee('500 Parts');
    }

    public function test_deactivated_user_cannot_open_supplier_directory(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Operator, 'is_active' => false]);
        $this->actingAsWithValidSession($actor);

        $this->get(route('suppliers.index'))->assertRedirect(route('login'));
    }

    private function signIn(UserRole $role): User
    {
        $actor = User::factory()->create(['role' => $role]);
        $this->actingAsWithValidSession($actor);

        return $actor;
    }
}
