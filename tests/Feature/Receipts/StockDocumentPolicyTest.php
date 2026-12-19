<?php

namespace Tests\Feature\Receipts;

use App\Enums\UserRole;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StockDocumentPolicyTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return [
            'administrator' => [UserRole::Admin],
            'manager' => [UserRole::Manager],
            'operator' => [UserRole::Operator],
        ];
    }

    #[DataProvider('roles')]
    public function test_current_warehouse_scope_applies_to_reads_and_creation(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $assigned = Warehouse::factory()->create();
        $unassigned = Warehouse::factory()->create();
        $actor->warehouses()->attach($assigned->id);
        $first = StockDocument::factory()->create(['warehouse_id' => $assigned->id]);
        $second = StockDocument::factory()->create(['warehouse_id' => $unassigned->id]);
        $gate = Gate::forUser($actor);

        $this->assertTrue($gate->allows('viewAny', StockDocument::class));
        $this->assertTrue($gate->allows('create', StockDocument::class));
        $this->assertTrue($gate->allows('create', [StockDocument::class, $assigned]));
        $this->assertTrue($gate->allows('view', $first));
        $this->assertSame($role === UserRole::Admin, $gate->allows('create', [StockDocument::class, $unassigned]));
        $this->assertSame($role === UserRole::Admin, $gate->allows('view', $second));
        $this->assertSame(
            $role === UserRole::Admin ? [$first->id, $second->id] : [$first->id],
            StockDocument::query()->visibleTo($actor)->orderBy('id')->pluck('id')->all(),
        );
    }

    public static function draftPermissions(): array
    {
        return [
            'admin own' => [UserRole::Admin, true, true, true],
            'admin other without assignment' => [UserRole::Admin, false, false, true],
            'manager own' => [UserRole::Manager, true, true, true],
            'manager other assigned' => [UserRole::Manager, false, true, true],
            'manager own unassigned' => [UserRole::Manager, true, false, false],
            'operator own assigned' => [UserRole::Operator, true, true, true],
            'operator other assigned' => [UserRole::Operator, false, true, false],
            'operator own unassigned' => [UserRole::Operator, true, false, false],
        ];
    }

    #[DataProvider('draftPermissions')]
    public function test_draft_edit_and_delete_permissions(UserRole $role, bool $own, bool $assigned, bool $allowed): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $warehouse = Warehouse::factory()->create();
        if ($assigned) {
            $actor->warehouses()->attach($warehouse->id);
        }
        $document = StockDocument::factory()->create([
            'warehouse_id' => $warehouse->id,
            'created_by' => $own ? $actor->id : User::factory()->create()->id,
        ]);

        $gate = Gate::forUser($actor);

        $this->assertSame($allowed, $gate->allows('update', $document));
        $this->assertSame($allowed, $gate->allows('delete', $document));
    }

    public function test_posted_and_reversed_documents_are_readable_but_not_editable(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $posted = StockDocument::factory()->posted()->create();
        $reversed = StockDocument::factory()->reversed()->create();
        $gate = Gate::forUser($actor);

        foreach ([$posted, $reversed] as $document) {
            $this->assertTrue($gate->allows('view', $document));
            $this->assertFalse($gate->allows('update', $document));
            $this->assertFalse($gate->allows('delete', $document));
        }
    }

    public function test_stale_manager_role_does_not_allow_editing_a_colleagues_draft(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);
        $document = StockDocument::factory()->create(['warehouse_id' => $warehouse->id]);
        DB::table('users')->where('id', $actor->id)->update(['role' => UserRole::Operator->value]);

        $gate = Gate::forUser($actor);

        $this->assertTrue($gate->allows('view', $document));
        $this->assertFalse($gate->allows('update', $document));
        $this->assertFalse($gate->allows('delete', $document));
    }

    public static function ineligibleStates(): array
    {
        return [
            'inactive' => [['is_active' => false]],
            'unverified' => [['email_verified_at' => null]],
        ];
    }

    #[DataProvider('ineligibleStates')]
    public function test_current_ineligible_actor_has_no_document_access(array $overrides): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $document = StockDocument::factory()->create(['created_by' => $actor->id]);
        DB::table('users')->where('id', $actor->id)->update($overrides);

        $gate = Gate::forUser($actor);

        $this->assertFalse($gate->allows('viewAny', StockDocument::class));
        $this->assertFalse($gate->allows('create', [StockDocument::class, $document->warehouse]));
        $this->assertFalse($gate->allows('view', $document));
        $this->assertFalse($gate->allows('update', $document));
        $this->assertFalse($gate->allows('delete', $document));
        $this->assertSame(0, StockDocument::query()->visibleTo($actor)->count());
    }

    public function test_unassigned_eligible_user_can_open_empty_directory_but_not_create_document(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $document = StockDocument::factory()->create();
        $gate = Gate::forUser($actor);

        $this->assertTrue($gate->allows('viewAny', StockDocument::class));
        $this->assertFalse($gate->allows('create', StockDocument::class));
        $this->assertFalse($gate->allows('view', $document));
        $this->assertSame(0, StockDocument::query()->visibleTo($actor)->count());
    }
}
