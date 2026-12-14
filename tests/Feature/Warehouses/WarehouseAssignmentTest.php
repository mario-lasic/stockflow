<?php

namespace Tests\Feature\Warehouses;

use App\Actions\Warehouses\AssignWarehouse;
use App\Actions\Warehouses\RemoveWarehouseAssignment;
use App\Enums\UserRole;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WarehouseAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public static function operationalRoles(): array
    {
        return [
            'manager' => [UserRole::Manager],
            'operator' => [UserRole::Operator],
        ];
    }

    #[DataProvider('operationalRoles')]
    public function test_administrator_can_assign_multiple_warehouses(UserRole $role): void
    {
        $actor = $this->administrator();
        $target = User::factory()->create(['role' => $role]);
        $first = Warehouse::factory()->create();
        $second = Warehouse::factory()->create();

        (new AssignWarehouse)->handle($actor, $target, $first);
        (new AssignWarehouse)->handle($actor, $target, $second);

        $this->assertEqualsCanonicalizing(
            [$first->id, $second->id],
            $target->warehouses()->pluck('warehouses.id')->all(),
        );
    }

    public function test_repeated_assignment_has_only_one_effect(): void
    {
        $actor = $this->administrator();
        $target = User::factory()->create();
        $warehouse = Warehouse::factory()->create();

        (new AssignWarehouse)->handle($actor, $target, $warehouse);
        (new AssignWarehouse)->handle($actor, $target, $warehouse);

        $this->assertDatabaseCount('user_warehouse', 1);
        $this->assertDatabaseHas('user_warehouse', [
            'user_id' => $target->id,
            'warehouse_id' => $warehouse->id,
        ]);
    }

    public function test_removal_revokes_only_the_selected_assignment(): void
    {
        $actor = $this->administrator();
        $target = User::factory()->create(['role' => UserRole::Manager]);
        $other = User::factory()->create();
        $first = Warehouse::factory()->create();
        $second = Warehouse::factory()->create();
        $target->warehouses()->attach([$first->id, $second->id]);
        $other->warehouses()->attach($first->id);
        $target->load('warehouses');

        (new RemoveWarehouseAssignment)->handle($actor, $target, $first);

        $this->assertDatabaseMissing('user_warehouse', [
            'user_id' => $target->id,
            'warehouse_id' => $first->id,
        ]);
        $this->assertDatabaseHas('user_warehouse', [
            'user_id' => $other->id,
            'warehouse_id' => $first->id,
        ]);
        $this->assertSame([$second->id], Warehouse::query()->visibleTo($target)->pluck('warehouses.id')->all());
        $this->assertTrue(Gate::forUser($target)->denies('view', $first));
        $this->assertTrue(Gate::forUser($target)->allows('view', $second));
    }

    public function test_removing_an_absent_assignment_is_safe(): void
    {
        $actor = $this->administrator();
        $target = User::factory()->create();
        $warehouse = Warehouse::factory()->create();

        (new RemoveWarehouseAssignment)->handle($actor, $target, $warehouse);
        (new RemoveWarehouseAssignment)->handle($actor, $target, $warehouse);

        $this->assertDatabaseCount('user_warehouse', 0);
        $this->assertDatabaseHas('warehouses', ['id' => $warehouse->id]);
        $this->assertDatabaseHas('users', ['id' => $target->id]);
    }

    public static function deniedAssignmentOperations(): array
    {
        $cases = [];

        foreach (['assign', 'remove'] as $operation) {
            foreach ([
                'manager' => [UserRole::Manager, true, true],
                'operator' => [UserRole::Operator, true, true],
                'inactive admin' => [UserRole::Admin, false, true],
                'unverified admin' => [UserRole::Admin, true, false],
            ] as $label => [$role, $active, $verified]) {
                $cases[$operation.' '.$label] = [$operation, $role, $active, $verified];
            }
        }

        return $cases;
    }

    #[DataProvider('deniedAssignmentOperations')]
    public function test_ineligible_actor_cannot_change_assignments(string $operation, UserRole $role, bool $active, bool $verified): void
    {
        $actor = User::factory()->create([
            'role' => $role,
            'is_active' => $active,
            'email_verified_at' => $verified ? now() : null,
        ]);
        $target = User::factory()->create();
        $warehouse = Warehouse::factory()->create();
        // An existing assignment must never grant administrative authority.
        $actor->warehouses()->attach($warehouse->id);
        if ($operation === 'remove') {
            $target->warehouses()->attach($warehouse->id);
        }

        try {
            $this->changeAssignment($operation, $actor, $target, $warehouse);
            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertSame($operation === 'remove', $target->warehouses()->whereKey($warehouse->id)->exists());
            $this->assertDatabaseCount('user_warehouse', $operation === 'remove' ? 2 : 1);
        }
    }

    public static function assignmentOperations(): array
    {
        return ['assign' => ['assign'], 'remove' => ['remove']];
    }

    #[DataProvider('assignmentOperations')]
    public function test_demoted_administrator_cannot_change_assignments_with_stale_actor(string $operation): void
    {
        $actor = $this->administrator();
        $target = User::factory()->create();
        $warehouse = Warehouse::factory()->create();
        if ($operation === 'remove') {
            $target->warehouses()->attach($warehouse->id);
        }
        $current = $actor->fresh();
        $current->role = UserRole::Manager;
        $current->save();

        try {
            $this->changeAssignment($operation, $actor, $target, $warehouse);
            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertSame($operation === 'remove', $target->warehouses()->whereKey($warehouse->id)->exists());
        }
    }

    public static function viewCases(): array
    {
        return [
            'global admin' => [UserRole::Admin, true, true, false, true],
            'assigned manager' => [UserRole::Manager, true, true, true, true],
            'unassigned manager' => [UserRole::Manager, true, true, false, false],
            'assigned operator' => [UserRole::Operator, true, true, true, true],
            'unassigned operator' => [UserRole::Operator, true, true, false, false],
            'inactive admin' => [UserRole::Admin, false, true, true, false],
            'inactive manager' => [UserRole::Manager, false, true, true, false],
            'unverified admin' => [UserRole::Admin, true, false, true, false],
            'unverified operator' => [UserRole::Operator, true, false, true, false],
        ];
    }

    #[DataProvider('viewCases')]
    public function test_view_policy_uses_current_warehouse_scope(UserRole $role, bool $active, bool $verified, bool $assigned, bool $allowed): void
    {
        $actor = User::factory()->create([
            'role' => $role,
            'is_active' => $active,
            'email_verified_at' => $verified ? now() : null,
        ]);
        // Inactive warehouses remain visible within the authorized read scope.
        $warehouse = Warehouse::factory()->inactive()->create();
        if ($assigned) {
            $actor->warehouses()->attach($warehouse->id);
        }

        $this->assertSame($allowed, Gate::forUser($actor)->allows('view', $warehouse));
    }

    public function test_view_policy_does_not_trust_stale_administrator_role(): void
    {
        $actor = $this->administrator();
        $warehouse = Warehouse::factory()->create();
        $current = $actor->fresh();
        $current->role = UserRole::Operator;
        $current->save();

        $this->assertTrue(Gate::forUser($actor)->denies('view', $warehouse));
    }

    #[DataProvider('operationalRoles')]
    public function test_assignment_grants_read_access_but_not_warehouse_management(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $gate = Gate::forUser($actor);

        $this->assertTrue($gate->allows('view', $warehouse));
        $this->assertTrue($gate->denies('create', Warehouse::class));
        foreach (['update', 'deactivate', 'reactivate', 'delete'] as $ability) {
            $this->assertTrue($gate->denies($ability, $warehouse));
        }
    }

    public function test_only_eligible_administrator_can_assign_warehouses_through_policy(): void
    {
        $target = User::factory()->create();
        $admin = $this->administrator();
        $manager = User::factory()->create(['role' => UserRole::Manager]);

        $this->assertTrue(Gate::forUser($admin)->allows('assignWarehouses', $target));
        $this->assertTrue(Gate::forUser($manager)->denies('assignWarehouses', $target));
    }

    private function administrator(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }

    private function changeAssignment(string $operation, User $actor, User $target, Warehouse $warehouse): void
    {
        if ($operation === 'assign') {
            (new AssignWarehouse)->handle($actor, $target, $warehouse);

            return;
        }

        (new RemoveWarehouseAssignment)->handle($actor, $target, $warehouse);
    }
}
