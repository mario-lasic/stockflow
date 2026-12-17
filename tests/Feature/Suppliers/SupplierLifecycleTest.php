<?php

namespace Tests\Feature\Suppliers;

use App\Actions\Suppliers\ArchiveSupplier;
use App\Actions\Suppliers\ReactivateSupplier;
use App\Enums\UserRole;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupplierLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_archive_and_reactivate_supplier_without_changing_identity(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $supplier = Supplier::factory()->create(['name' => 'Lifecycle Supplier']);
        $original = $supplier->fresh()->getAttributes();

        (new ArchiveSupplier)->handle($actor, $supplier);

        $this->assertFalse($supplier->fresh()->is_active);
        $this->assertDatabaseCount('suppliers', 1);
        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id, 'name' => 'Lifecycle Supplier']);

        (new ReactivateSupplier)->handle($actor, $supplier->fresh());

        $this->assertTrue($supplier->fresh()->is_active);
        $this->assertDatabaseCount('suppliers', 1);
        foreach (['id', 'name', 'contact_name', 'email', 'phone', 'address', 'created_at'] as $attribute) {
            $this->assertSame($original[$attribute], $supplier->fresh()->getAttributes()[$attribute]);
        }
    }

    public static function lifecycleOperations(): array
    {
        return ['archive' => ['archive', false], 'reactivate' => ['reactivate', true]];
    }

    #[DataProvider('lifecycleOperations')]
    public function test_repeated_operation_does_not_change_supplier_or_timestamp(string $operation, bool $targetStatus): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $supplier = Supplier::factory()->create(['is_active' => $targetStatus]);
        $original = $supplier->fresh()->getAttributes();
        $this->travel(1)->minutes();

        $this->changeStatus($operation, $actor, $supplier);

        $this->assertSame($original, $supplier->fresh()->getAttributes());
    }

    #[DataProvider('lifecycleOperations')]
    public function test_operation_uses_current_supplier_status(string $operation, bool $targetStatus): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $supplier = Supplier::factory()->create(['is_active' => $targetStatus]);
        $current = $supplier->fresh();
        $current->is_active = ! $targetStatus;
        $current->save();
        $this->changeStatus($operation, $actor, $supplier);
        $this->assertSame($targetStatus, $supplier->fresh()->is_active);
    }

    #[DataProvider('lifecycleOperations')]
    public function test_lifecycle_operation_does_not_persist_unrelated_dirty_attributes(string $operation, bool $targetStatus): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $supplier = Supplier::factory()->create(['is_active' => ! $targetStatus, 'name' => 'Original Supplier']);
        $original = $supplier->fresh()->getAttributes();
        $supplier->name = 'Unauthorized name';
        $supplier->contact_name = 'Unauthorized contact';
        $supplier->email = 'unauthorized@example.test';
        $supplier->address = 'Unauthorized address';
        $supplier->is_active = $targetStatus;

        $this->changeStatus($operation, $actor, $supplier);

        $current = $supplier->fresh()->getAttributes();
        $this->assertSame($targetStatus, $supplier->fresh()->is_active);
        unset($original['is_active'], $original['updated_at'], $current['is_active'], $current['updated_at']);
        $this->assertSame($original, $current);
    }

    public static function deniedOperations(): array
    {
        $cases = [];

        foreach (self::lifecycleOperations() as [$operation, $targetStatus]) {
            foreach ([
                'manager' => [UserRole::Manager, true, true],
                'operator' => [UserRole::Operator, true, true],
                'inactive admin' => [UserRole::Admin, false, true],
                'unverified admin' => [UserRole::Admin, true, false],
            ] as $label => [$role, $active, $verified]) {
                foreach ([false, true] as $alreadyTargetStatus) {
                    $cases[$operation.' / '.$label.' / '.($alreadyTargetStatus ? 'no-op' : 'transition')] = [
                        $operation, $role, $active, $verified,
                        $alreadyTargetStatus ? $targetStatus : ! $targetStatus,
                    ];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('deniedOperations')]
    public function test_ineligible_actor_cannot_change_supplier_status(string $operation, UserRole $role, bool $active, bool $verified, bool $supplierStatus): void
    {
        $actor = User::factory()->create([
            'role' => $role,
            'is_active' => $active,
            'email_verified_at' => $verified ? now() : null,
        ]);
        $supplier = Supplier::factory()->create(['is_active' => $supplierStatus]);
        $original = $supplier->fresh()->getAttributes();

        try {
            $this->changeStatus($operation, $actor, $supplier);
            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertSame($original, $supplier->fresh()->getAttributes());
            $this->assertDatabaseCount('suppliers', 1);
        }
    }

    #[DataProvider('lifecycleOperations')]
    public function test_demoted_administrator_cannot_use_stale_actor(string $operation, bool $targetStatus): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $supplier = Supplier::factory()->create(['is_active' => ! $targetStatus]);
        $original = $supplier->fresh()->getAttributes();
        $currentActor = $actor->fresh();
        $currentActor->role = UserRole::Manager;
        $currentActor->save();

        try {
            $this->changeStatus($operation, $actor, $supplier);
            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertSame($original, $supplier->fresh()->getAttributes());
        }
    }

    public static function policyPersonas(): array
    {
        return [
            'administrator' => [UserRole::Admin, true, true, true, true, true],
            'manager' => [UserRole::Manager, true, true, true, true, false],
            'operator' => [UserRole::Operator, true, true, true, false, false],
            'inactive administrator' => [UserRole::Admin, false, true, false, false, false],
            'unverified administrator' => [UserRole::Admin, true, false, false, false, false],
        ];
    }

    #[DataProvider('policyPersonas')]
    public function test_read_edit_and_lifecycle_permissions_are_separate(UserRole $role, bool $active, bool $verified, bool $canRead, bool $canEdit, bool $canChangeStatus): void
    {
        $actor = User::factory()->create([
            'role' => $role,
            'is_active' => $active,
            'email_verified_at' => $verified ? now() : null,
        ]);
        $activeSupplier = Supplier::factory()->create();
        $archivedSupplier = Supplier::factory()->create(['is_active' => false]);
        $gate = Gate::forUser($actor);

        $this->assertSame($canRead, $gate->allows('viewAny', Supplier::class));
        $this->assertSame($canRead, $gate->allows('view', $activeSupplier));
        $this->assertSame($canRead, $gate->allows('view', $archivedSupplier));
        $this->assertSame($canEdit, $gate->allows('create', Supplier::class));
        $this->assertSame($canEdit, $gate->allows('update', $activeSupplier));
        $this->assertSame($canEdit, $gate->allows('update', $archivedSupplier));
        $this->assertSame($canChangeStatus, $gate->allows('archive', $activeSupplier));
        $this->assertSame($canChangeStatus, $gate->allows('reactivate', $archivedSupplier));
        $this->assertFalse($gate->allows('delete', $activeSupplier));
        $this->assertFalse($gate->allows('restore', $archivedSupplier));
        $this->assertFalse($gate->allows('forceDelete', $archivedSupplier));
    }

    public function test_lifecycle_policy_uses_persisted_role_without_mutating_actor(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $supplier = Supplier::factory()->create();
        $currentActor = $actor->fresh();
        $currentActor->role = UserRole::Manager;
        $currentActor->save();

        $this->assertFalse(Gate::forUser($actor)->allows('archive', $supplier));
        $this->assertFalse(Gate::forUser($actor)->allows('reactivate', $supplier));
        $this->assertSame(UserRole::Admin, $actor->role);
    }

    public function test_non_persisted_administrator_has_no_lifecycle_permissions(): void
    {
        $actor = User::factory()->make(['role' => UserRole::Admin]);
        $supplier = Supplier::factory()->create();

        $this->assertFalse(Gate::forUser($actor)->allows('viewAny', Supplier::class));
        $this->assertFalse(Gate::forUser($actor)->allows('create', Supplier::class));
        $this->assertFalse(Gate::forUser($actor)->allows('update', $supplier));
        $this->assertFalse(Gate::forUser($actor)->allows('archive', $supplier));
        $this->assertFalse(Gate::forUser($actor)->allows('reactivate', $supplier));
    }

    private function changeStatus(string $operation, User $actor, Supplier $supplier): void
    {
        if ($operation === 'archive') {
            (new ArchiveSupplier)->handle($actor, $supplier);
        } else {
            (new ReactivateSupplier)->handle($actor, $supplier);
        }
    }
}
