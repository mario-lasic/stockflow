<?php

namespace Tests\Feature\Warehouses;

use App\Actions\Users\ChangeUserRole;
use App\Actions\Warehouses\CreateWarehouse;
use App\Actions\Warehouses\DeactivateWarehouse;
use App\Actions\Warehouses\ReactivateWarehouse;
use App\Actions\Warehouses\UpdateWarehouse;
use App\Enums\UserRole;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WarehouseLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_create_warehouse_with_canonical_code(): void
    {
        $warehouse = (new CreateWarehouse)->handle(
            $this->administrator(),
            ' wh-001 ',
            'Main Warehouse',
            'Industrial Road 10',
        );

        $this->assertDatabaseHas('warehouses', [
            'id' => $warehouse->id,
            'code' => 'WH-001',
            'name' => 'Main Warehouse',
            'address' => 'Industrial Road 10',
            'is_active' => true,
        ]);
    }

    public function test_administrator_can_update_details_without_changing_identity_or_status(): void
    {
        $warehouse = Warehouse::factory()->inactive()->create(['code' => 'WH-001']);

        (new UpdateWarehouse)->handle(
            $this->administrator(),
            $warehouse,
            'Renamed Warehouse',
            'Industrial Road 20',
        );

        $this->assertDatabaseHas('warehouses', [
            'id' => $warehouse->id,
            'code' => 'WH-001',
            'name' => 'Renamed Warehouse',
            'address' => 'Industrial Road 20',
            'is_active' => false,
        ]);
        $this->assertDatabaseCount('warehouses', 1);
    }

    public function test_administrator_can_deactivate_and_reactivate_empty_warehouse(): void
    {
        $actor = $this->administrator();
        $warehouse = Warehouse::factory()->create(['code' => 'WH-001']);

        (new DeactivateWarehouse)->handle($actor, $warehouse);

        $this->assertDatabaseHas('warehouses', [
            'id' => $warehouse->id,
            'code' => 'WH-001',
            'is_active' => false,
        ]);

        (new ReactivateWarehouse)->handle($actor, $warehouse->refresh());

        $this->assertDatabaseHas('warehouses', [
            'id' => $warehouse->id,
            'code' => 'WH-001',
            'is_active' => true,
        ]);
        $this->assertDatabaseCount('warehouses', 1);
    }

    public function test_repeated_status_changes_preserve_the_warehouse(): void
    {
        $actor = $this->administrator();
        $warehouse = Warehouse::factory()->inactive()->create();
        $original = $warehouse->fresh()->getAttributes();
        $this->travel(1)->minutes();

        (new DeactivateWarehouse)->handle($actor, $warehouse);

        $this->assertSame($original, $warehouse->fresh()->getAttributes());

        (new ReactivateWarehouse)->handle($actor, $warehouse->refresh());
        $reactivated = $warehouse->fresh()->getAttributes();
        $this->travel(1)->minutes();

        (new ReactivateWarehouse)->handle($actor, $warehouse->refresh());

        $this->assertSame($reactivated, $warehouse->fresh()->getAttributes());
    }

    public static function warehouseStatuses(): array
    {
        return ['active' => [true], 'inactive' => [false]];
    }

    #[DataProvider('warehouseStatuses')]
    public function test_duplicate_canonical_code_is_rejected(bool $isActive): void
    {
        Warehouse::factory()->create([
            'code' => 'WH-001',
            'is_active' => $isActive,
        ]);

        try {
            (new CreateWarehouse)->handle(
                $this->administrator(),
                ' wh-001 ',
                'Another Warehouse',
                'Industrial Road 20',
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('code', $exception->errors());
        }

        $this->assertDatabaseCount('warehouses', 1);
        $this->assertDatabaseHas('warehouses', ['code' => 'WH-001', 'is_active' => $isActive]);
    }

    public static function invalidCreationData(): array
    {
        return [
            'blank code' => ['   ', 'Main Warehouse', 'Industrial Road 10', 'code'],
            'internal whitespace' => ['WH 001', 'Main Warehouse', 'Industrial Road 10', 'code'],
            'underscore' => ['WH_001', 'Main Warehouse', 'Industrial Road 10', 'code'],
            'Unicode' => ['WH-ß', 'Main Warehouse', 'Industrial Road 10', 'code'],
            'too long code' => [str_repeat('A', 33), 'Main Warehouse', 'Industrial Road 10', 'code'],
            'blank name' => ['WH-001', '   ', 'Industrial Road 10', 'name'],
            'too long name' => ['WH-001', str_repeat('A', 256), 'Industrial Road 10', 'name'],
            'blank address' => ['WH-001', 'Main Warehouse', '   ', 'address'],
            'too long address' => ['WH-001', 'Main Warehouse', str_repeat('A', 256), 'address'],
        ];
    }

    #[DataProvider('invalidCreationData')]
    public function test_creation_rejects_invalid_data(string $code, string $name, string $address, string $field): void
    {
        try {
            (new CreateWarehouse)->handle($this->administrator(), $code, $name, $address);

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }

        $this->assertDatabaseCount('warehouses', 0);
    }

    public static function invalidUpdateData(): array
    {
        return [
            'blank name' => ['   ', 'New Address', 'name'],
            'too long name' => [str_repeat('A', 256), 'New Address', 'name'],
            'blank address' => ['New Name', '   ', 'address'],
            'too long address' => ['New Name', str_repeat('A', 256), 'address'],
        ];
    }

    #[DataProvider('invalidUpdateData')]
    public function test_update_rejects_invalid_data_without_partial_changes(string $name, string $address, string $field): void
    {
        $warehouse = Warehouse::factory()->create();
        $original = $warehouse->fresh()->getAttributes();

        try {
            (new UpdateWarehouse)->handle($this->administrator(), $warehouse, $name, $address);

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }

        $this->assertSame($original, $warehouse->fresh()->getAttributes());
    }

    public static function deniedOperations(): array
    {
        $cases = [];

        foreach (['create', 'update', 'deactivate', 'reactivate'] as $operation) {
            foreach ([
                'manager' => [UserRole::Manager, true, true],
                'operator' => [UserRole::Operator, true, true],
                'inactive admin' => [UserRole::Admin, false, true],
                'unverified admin' => [UserRole::Admin, true, false],
            ] as $persona => [$role, $active, $verified]) {
                $cases["$persona / $operation"] = [$operation, $role, $active, $verified];
            }
        }

        return $cases;
    }

    #[DataProvider('deniedOperations')]
    public function test_ineligible_actor_cannot_manage_warehouses(string $operation, UserRole $role, bool $active, bool $verified): void
    {
        $actor = User::factory()->create([
            'role' => $role,
            'is_active' => $active,
            'email_verified_at' => $verified ? now() : null,
        ]);
        $warehouse = Warehouse::factory()->create(['is_active' => $operation !== 'reactivate']);
        $original = $warehouse->fresh()->getAttributes();

        try {
            match ($operation) {
                'create' => (new CreateWarehouse)->handle($actor, 'NEW-001', 'New Warehouse', 'New Address'),
                'update' => (new UpdateWarehouse)->handle($actor, $warehouse, 'New Name', 'New Address'),
                'deactivate' => (new DeactivateWarehouse)->handle($actor, $warehouse),
                'reactivate' => (new ReactivateWarehouse)->handle($actor, $warehouse),
            };

            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertSame($original, $warehouse->fresh()->getAttributes());
            $this->assertDatabaseCount('warehouses', 1);
        }
    }

    public function test_demoted_administrator_cannot_create_warehouse_using_stale_actor(): void
    {
        $actor = $this->administrator();
        $currentActor = $actor->fresh();

        (new ChangeUserRole)->handle($this->administrator(), $currentActor, UserRole::Manager);

        try {
            (new CreateWarehouse)->handle($actor, 'WH-001', 'Main Warehouse', 'Industrial Road 10');

            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('warehouses', 0);
        }
    }

    public function test_administrator_can_access_warehouse_directory_including_inactive_warehouses(): void
    {
        $actor = $this->administrator();
        $warehouse = Warehouse::factory()->inactive()->create();

        $this->assertTrue(Gate::forUser($actor)->allows('viewAny', Warehouse::class));
        $this->assertTrue(Gate::forUser($actor)->allows('view', $warehouse));
    }

    private function administrator(): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);
    }

    public static function existingWarehouseOperations(): array
    {
        return [
            'update' => ['update'],
            'deactivate' => ['deactivate'],
            'reactivate' => ['reactivate'],
        ];
    }

    #[DataProvider('existingWarehouseOperations')]
    public function test_demoted_administrator_cannot_manage_warehouse_using_stale_actor(
        string $operation,
    ): void {
        $actor = $this->administrator();

        $warehouse = Warehouse::factory()->create([
            'is_active' => $operation !== 'reactivate',
        ]);

        $original = $warehouse->fresh()->getAttributes();

        (new ChangeUserRole)->handle(
            $this->administrator(),
            $actor->fresh(),
            UserRole::Manager,
        );

        try {
            match ($operation) {
                'update' => (new UpdateWarehouse)->handle(
                    $actor,
                    $warehouse,
                    'New Name',
                    'New Address',
                ),
                'deactivate' => (new DeactivateWarehouse)->handle(
                    $actor,
                    $warehouse,
                ),
                'reactivate' => (new ReactivateWarehouse)->handle(
                    $actor,
                    $warehouse,
                ),
            };

            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertSame(
                $original,
                $warehouse->fresh()->getAttributes(),
            );
        }
    }

    public function test_deactivation_uses_current_warehouse_status(): void
    {
        $actor = $this->administrator();
        $warehouse = Warehouse::factory()->inactive()->create();

        (new ReactivateWarehouse)->handle(
            $actor,
            $warehouse->fresh(),
        );

        (new DeactivateWarehouse)->handle($actor, $warehouse);

        $this->assertFalse($warehouse->fresh()->is_active);
    }

    public function test_reactivation_uses_current_warehouse_status(): void
    {
        $actor = $this->administrator();
        $warehouse = Warehouse::factory()->create();

        (new DeactivateWarehouse)->handle(
            $actor,
            $warehouse->fresh(),
        );

        (new ReactivateWarehouse)->handle($actor, $warehouse);

        $this->assertTrue($warehouse->fresh()->is_active);
    }

    #[DataProvider('existingWarehouseOperations')]
    public function test_warehouse_operation_does_not_persist_unrelated_dirty_attributes(
        string $operation,
    ): void {
        $actor = $this->administrator();

        $warehouse = Warehouse::factory()->create([
            'code' => 'WH-001',
            'name' => 'Original Warehouse',
            'address' => 'Original Address',
            'is_active' => $operation !== 'reactivate',
        ]);

        $warehouse->code = 'UNAUTHORIZED-CODE';
        $warehouse->name = 'Unauthorized Name';
        $warehouse->address = 'Unauthorized Address';
        $warehouse->is_active = ! $warehouse->is_active;

        match ($operation) {
            'update' => (new UpdateWarehouse)->handle(
                $actor,
                $warehouse,
                'Updated Warehouse',
                'Updated Address',
            ),
            'deactivate' => (new DeactivateWarehouse)->handle(
                $actor,
                $warehouse,
            ),
            'reactivate' => (new ReactivateWarehouse)->handle(
                $actor,
                $warehouse,
            ),
        };

        $this->assertDatabaseHas('warehouses', [
            'id' => $warehouse->id,
            'code' => 'WH-001',
            'name' => $operation === 'update'
                ? 'Updated Warehouse'
                : 'Original Warehouse',
            'address' => $operation === 'update'
                ? 'Updated Address'
                : 'Original Address',
            'is_active' => $operation !== 'deactivate',
        ]);
    }
}
