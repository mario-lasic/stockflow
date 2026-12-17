<?php

namespace Tests\Feature\Suppliers;

use App\Actions\Suppliers\CreateSupplier;
use App\Actions\Suppliers\UpdateSupplier;
use App\Enums\UserRole;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupplierManagementTest extends TestCase
{
    use RefreshDatabase;

    public static function editors(): array
    {
        return [
            'administrator' => [UserRole::Admin],
            'manager' => [UserRole::Manager],
        ];
    }

    #[DataProvider('editors')]
    public function test_catalog_editor_can_create_supplier_without_warehouse_assignment(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);

        $supplier = (new CreateSupplier)->handle(
            $actor,
            'Industrial Components',
            'Alex Smith',
            'orders@example.test',
            '+385 35 123 456',
            'Industrial Street 12',
        );

        $this->assertDatabaseHas('suppliers', [
            'id' => $supplier->id,
            'name' => 'Industrial Components',
            'contact_name' => 'Alex Smith',
            'email' => 'orders@example.test',
            'phone' => '+385 35 123 456',
            'address' => 'Industrial Street 12',
            'is_active' => true,
        ]);
        $this->assertTrue($supplier->fresh()->is_active);
    }

    #[DataProvider('editors')]
    public function test_catalog_editor_can_update_archived_supplier_without_changing_status_or_identity(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $supplier = Supplier::factory()->create(['is_active' => false]);
        $original = $supplier->fresh()->getAttributes();
        $supplier->is_active = true;

        $updated = (new UpdateSupplier)->handle(
            $actor,
            $supplier,
            'Updated Supplier',
            'Jamie Morgan',
            'purchasing@example.test',
            '+385 35 456 789',
            'New Address 10',
        );

        $this->assertSame($supplier->id, $updated->id);
        $this->assertDatabaseHas('suppliers', [
            'id' => $supplier->id,
            'name' => 'Updated Supplier',
            'contact_name' => 'Jamie Morgan',
            'email' => 'purchasing@example.test',
            'phone' => '+385 35 456 789',
            'address' => 'New Address 10',
            'is_active' => false,
        ]);
        $this->assertSame($original['created_at'], $updated->fresh()->getAttributes()['created_at']);
    }

    public function test_contact_details_are_optional_and_can_be_cleared(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);

        $supplier = (new CreateSupplier)->handle($actor, 'Minimal Supplier', null, null, null, null);
        $this->assertDatabaseHas('suppliers', [
            'id' => $supplier->id,
            'contact_name' => null,
            'email' => null,
            'phone' => null,
            'address' => null,
        ]);

        $supplier = Supplier::factory()->create();

        (new UpdateSupplier)->handle($actor, $supplier, 'Minimal Supplier', null, null, null, null);

        $this->assertDatabaseHas('suppliers', [
            'id' => $supplier->id,
            'name' => 'Minimal Supplier',
            'contact_name' => null,
            'email' => null,
            'phone' => null,
            'address' => null,
            'is_active' => true,
        ]);
        $this->assertDatabaseCount('suppliers', 2);
    }

    public function test_supplier_name_does_not_have_to_be_unique(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        Supplier::factory()->create(['name' => 'Shared Name', 'is_active' => false]);

        $other = (new CreateSupplier)->handle($actor, 'Shared Name', null, null, null, null);

        $this->assertDatabaseCount('suppliers', 2);
        $this->assertTrue($other->fresh()->is_active);
    }

    public static function invalidSupplierData(): array
    {
        return [
            'empty name' => [['name' => ''], 'name'],
            'blank name' => [['name' => '   '], 'name'],
            'name too long' => [['name' => str_repeat('N', 256)], 'name'],
            'contact name too long' => [['contact_name' => str_repeat('C', 256)], 'contact_name'],
            'invalid email' => [['email' => 'not-an-email'], 'email'],
            'email too long' => [['email' => str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 57).'.test'], 'email'],
            'phone too long' => [['phone' => str_repeat('1', 51)], 'phone'],
        ];
    }

    #[DataProvider('invalidSupplierData')]
    public function test_creation_rejects_invalid_data(array $overrides, string $field): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $data = $this->supplierData($overrides);

        try {
            (new CreateSupplier)->handle($actor, ...array_values($data));
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }

        $this->assertDatabaseCount('suppliers', 0);
    }

    #[DataProvider('invalidSupplierData')]
    public function test_update_rejects_invalid_data_without_partial_changes(array $overrides, string $field): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $supplier = Supplier::factory()->create();
        $original = $supplier->fresh()->getAttributes();
        $data = $this->supplierData($overrides);

        try {
            (new UpdateSupplier)->handle($actor, $supplier, ...array_values($data));
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }

        $this->assertSame($original, $supplier->fresh()->getAttributes());
    }

    public static function deniedEditors(): array
    {
        return [
            'operator' => [UserRole::Operator, true, true],
            'inactive administrator' => [UserRole::Admin, false, true],
            'unverified administrator' => [UserRole::Admin, true, false],
            'inactive manager' => [UserRole::Manager, false, true],
            'unverified manager' => [UserRole::Manager, true, false],
        ];
    }

    #[DataProvider('deniedEditors')]
    public function test_ineligible_actor_cannot_create_or_update_supplier(UserRole $role, bool $active, bool $verified): void
    {
        $actor = User::factory()->create([
            'role' => $role,
            'is_active' => $active,
            'email_verified_at' => $verified ? now() : null,
        ]);

        $this->assertManagementDenied($actor);
    }

    public function test_demoted_manager_cannot_manage_suppliers_using_stale_actor(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $current = $actor->fresh();
        $current->role = UserRole::Operator;
        $current->save();

        $this->assertManagementDenied($actor);
    }

    public function test_deactivated_user_cannot_view_shared_directory_using_stale_actor(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Operator]);
        $supplier = Supplier::factory()->create();
        $current = $actor->fresh();
        $current->is_active = false;
        $current->save();

        $this->assertFalse(Gate::forUser($actor)->allows('viewAny', Supplier::class));
        $this->assertFalse(Gate::forUser($actor)->allows('view', $supplier));
        $this->assertTrue($actor->is_active);
    }

    private function assertManagementDenied(User $actor): void
    {
        $supplier = Supplier::factory()->create();
        $original = $supplier->fresh()->getAttributes();
        $data = array_values($this->supplierData(['name' => '']));

        try {
            (new CreateSupplier)->handle($actor, ...$data);
            $this->fail('Expected create authorization to be denied.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('suppliers', 1);
        }

        try {
            (new UpdateSupplier)->handle($actor, $supplier, ...$data);
            $this->fail('Expected update authorization to be denied.');
        } catch (AuthorizationException) {
            $this->assertSame($original, $supplier->fresh()->getAttributes());
        }
    }

    private function supplierData(array $overrides = []): array
    {
        return array_replace([
            'name' => 'Valid Supplier',
            'contact_name' => 'Alex Smith',
            'email' => 'orders@example.test',
            'phone' => '+385 35 123 456',
            'address' => 'Industrial Street 12',
        ], $overrides);
    }
}
