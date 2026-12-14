<?php

namespace Tests\Feature\Warehouses;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WarehouseAssignmentScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_and_warehouses_have_many_to_many_relationships(): void
    {
        $manager = User::factory()->create(['role' => UserRole::Manager]);
        $operator = User::factory()->create(['role' => UserRole::Operator]);
        $first = Warehouse::factory()->create();
        $second = Warehouse::factory()->create();

        $manager->warehouses()->attach([$first->id, $second->id]);
        $operator->warehouses()->attach($first->id);

        $this->assertEqualsCanonicalizing([$first->id, $second->id], $manager->warehouses()->pluck('warehouses.id')->all());
        $this->assertEqualsCanonicalizing([$manager->id, $operator->id], $first->users()->pluck('users.id')->all());
        $this->assertSame([$first->id], $operator->warehouses()->pluck('warehouses.id')->all());
        $this->assertSame([$manager->id], $second->users()->pluck('users.id')->all());
    }

    public function test_database_rejects_duplicate_assignments(): void
    {
        $user = User::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $data = ['user_id' => $user->id, 'warehouse_id' => $warehouse->id];

        DB::table('user_warehouse')->insert($data);
        $this->assertAssignmentRejected($data, '23505');

        $this->assertDatabaseCount('user_warehouse', 1);
    }

    public static function missingReferences(): array
    {
        return [
            'missing user' => ['user_id'],
            'missing warehouse' => ['warehouse_id'],
        ];
    }

    #[DataProvider('missingReferences')]
    public function test_database_rejects_orphan_assignments(string $column): void
    {
        $user = User::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $data = ['user_id' => $user->id, 'warehouse_id' => $warehouse->id];
        $data[$column] = -1;

        $this->assertAssignmentRejected($data, '23503');

        $this->assertDatabaseCount('user_warehouse', 0);
    }

    public static function visibilityCases(): array
    {
        return [
            'administrator without assignments' => [UserRole::Admin, true, true, false, 'all'],
            'manager with assignments' => [UserRole::Manager, true, true, true, 'assigned'],
            'operator with assignments' => [UserRole::Operator, true, true, true, 'assigned'],
            'unassigned manager' => [UserRole::Manager, true, true, false, 'none'],
            'unassigned operator' => [UserRole::Operator, true, true, false, 'none'],
            'inactive administrator' => [UserRole::Admin, false, true, true, 'none'],
            'inactive manager' => [UserRole::Manager, false, true, true, 'none'],
            'unverified administrator' => [UserRole::Admin, true, false, true, 'none'],
            'unverified operator' => [UserRole::Operator, true, false, true, 'none'],
        ];
    }

    #[DataProvider('visibilityCases')]
    public function test_scope_returns_only_authorized_warehouses(
        UserRole $role,
        bool $active,
        bool $verified,
        bool $assigned,
        string $visibility,
    ): void {
        $actor = User::factory()->create([
            'role' => $role,
            'is_active' => $active,
            'email_verified_at' => $verified ? now() : null,
        ]);
        $first = Warehouse::factory()->create();
        $second = Warehouse::factory()->inactive()->create();
        $third = Warehouse::factory()->create();

        if ($assigned) {
            $actor->warehouses()->attach([$first->id, $second->id]);
        }

        $expected = match ($visibility) {
            'all' => [$first->id, $second->id, $third->id],
            'assigned' => [$first->id, $second->id],
            'none' => [],
        };

        $this->assertEqualsCanonicalizing(
            $expected,
            Warehouse::query()->visibleTo($actor)->pluck('warehouses.id')->all(),
        );
    }

    public function test_removed_assignment_is_not_visible_even_with_loaded_relationship(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $first = Warehouse::factory()->create();
        $second = Warehouse::factory()->create();
        $actor->warehouses()->attach([$first->id, $second->id]);
        $actor->load('warehouses');

        $actor->warehouses()->detach($first->id);

        $this->assertSame([$second->id], Warehouse::query()->visibleTo($actor)->pluck('warehouses.id')->all());
    }

    public function test_scope_uses_current_actor_role_after_demotion(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $first = Warehouse::factory()->create();
        Warehouse::factory()->create();
        $actor->warehouses()->attach($first->id);

        $current = $actor->fresh();
        $current->role = UserRole::Manager;
        $current->save();

        $this->assertSame([$first->id], Warehouse::query()->visibleTo($actor)->pluck('warehouses.id')->all());
    }

    public function test_direct_lookup_is_limited_to_assigned_warehouses(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Operator]);
        $assigned = Warehouse::factory()->create();
        $unassigned = Warehouse::factory()->create();
        $actor->warehouses()->attach($assigned->id);

        $this->assertNotNull(Warehouse::query()->visibleTo($actor)->find($assigned->id));
        $this->assertNull(Warehouse::query()->visibleTo($actor)->find($unassigned->id));
    }

    private function assertAssignmentRejected(array $data, string $sqlState): void
    {
        try {
            DB::transaction(function () use ($data): void {
                DB::table('user_warehouse')->insert($data);
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, (string) $exception->getCode());
        }
    }

    public function test_scope_checks_actor_role_at_query_execution(): void
    {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $assigned = Warehouse::factory()->create();
        Warehouse::factory()->create();

        $actor->warehouses()->attach($assigned->id);

        $query = Warehouse::query()->visibleTo($actor);

        $current = $actor->fresh();
        $current->role = UserRole::Manager;
        $current->save();

        $this->assertSame(
            [$assigned->id],
            $query->pluck('warehouses.id')->all(),
        );
    }

    public function test_scope_checks_actor_activity_at_query_execution(): void
    {
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        Warehouse::factory()->count(2)->create();

        $query = Warehouse::query()->visibleTo($actor);

        $current = $actor->fresh();
        $current->is_active = false;
        $current->save();

        $this->assertSame(
            [],
            $query->pluck('warehouses.id')->all(),
        );
    }

    public function test_scope_denies_non_persisted_actor(): void
    {
        $actor = User::factory()->make([
            'role' => UserRole::Admin,
        ]);

        Warehouse::factory()->create();

        $this->assertSame(
            [],
            Warehouse::query()
                ->visibleTo($actor)
                ->pluck('warehouses.id')
                ->all(),
        );
    }


}
