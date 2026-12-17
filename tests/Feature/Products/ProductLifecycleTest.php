<?php

namespace Tests\Feature\Products;

use App\Actions\Products\ArchiveProduct;
use App\Actions\Products\ReactivateProduct;
use App\Enums\UserRole;
use App\Models\Product;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProductLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_archive_and_reactivate_product_without_changing_identity(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create(['sku' => 'LIFECYCLE-001']);
        $original = $product->getAttributes();

        (new ArchiveProduct)->handle($actor, $product);

        $this->assertFalse($product->fresh()->is_active);
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'sku' => 'LIFECYCLE-001']);

        (new ReactivateProduct)->handle($actor, $product->fresh());

        $this->assertTrue($product->fresh()->is_active);
        $this->assertDatabaseCount('products', 1);
        $this->assertSame($original['sku'], $product->fresh()->sku);
        $this->assertSame($original['category_id'], $product->fresh()->category_id);
        $this->assertSame($original['name'], $product->fresh()->name);
        $this->assertSame($original['description'], $product->fresh()->description);
        $this->assertSame($original['unit'], $product->fresh()->unit->value);
    }

    public static function lifecycleOperations(): array
    {
        return ['archive' => ['archive', false], 'reactivate' => ['reactivate', true]];
    }

    #[DataProvider('lifecycleOperations')]
    public function test_repeated_operation_does_not_change_product_or_timestamp(string $operation, bool $targetStatus): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create(['is_active' => $targetStatus]);
        $original = $product->fresh()->getAttributes();
        $this->travel(1)->minutes();

        $this->changeStatus($operation, $actor, $product);

        $this->assertSame($original, $product->fresh()->getAttributes());
    }

    #[DataProvider('lifecycleOperations')]
    public function test_operation_uses_current_product_status(string $operation, bool $targetStatus): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create(['is_active' => $targetStatus]);
        $current = $product->fresh();
        $current->is_active = ! $targetStatus;
        $current->save();

        $this->changeStatus($operation, $actor, $product);

        $this->assertSame($targetStatus, $product->fresh()->is_active);
    }

    #[DataProvider('lifecycleOperations')]
    public function test_lifecycle_operation_does_not_persist_unrelated_dirty_attributes(string $operation, bool $targetStatus): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create(['is_active' => ! $targetStatus, 'sku' => 'ORIGINAL-001']);
        $original = $product->fresh()->getAttributes();
        $product->sku = 'UNAUTHORIZED-001';
        $product->name = 'Unauthorized name';
        $product->description = 'Unauthorized description';
        $product->is_active = $targetStatus;

        $this->changeStatus($operation, $actor, $product);

        $current = $product->fresh()->getAttributes();
        $this->assertSame($targetStatus, $product->fresh()->is_active);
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
    public function test_ineligible_actor_cannot_change_product_status(string $operation, UserRole $role, bool $active, bool $verified, bool $productStatus): void
    {
        $actor = User::factory()->create([
            'role' => $role,
            'is_active' => $active,
            'email_verified_at' => $verified ? now() : null,
        ]);
        $product = Product::factory()->create(['is_active' => $productStatus]);
        $original = $product->fresh()->getAttributes();

        try {
            $this->changeStatus($operation, $actor, $product);
            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertSame($original, $product->fresh()->getAttributes());
            $this->assertDatabaseCount('products', 1);
        }
    }

    #[DataProvider('lifecycleOperations')]
    public function test_demoted_administrator_cannot_use_stale_actor(string $operation, bool $targetStatus): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create(['is_active' => ! $targetStatus]);
        $original = $product->fresh()->getAttributes();
        $currentActor = $actor->fresh();
        $currentActor->role = UserRole::Manager;
        $currentActor->save();

        try {
            $this->changeStatus($operation, $actor, $product);
            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertSame($original, $product->fresh()->getAttributes());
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
        $activeProduct = Product::factory()->create();
        $archivedProduct = Product::factory()->create(['is_active' => false]);
        $gate = Gate::forUser($actor);

        $this->assertSame($canRead, $gate->allows('viewAny', Product::class));
        $this->assertSame($canRead, $gate->allows('view', $archivedProduct));
        $this->assertSame($canEdit, $gate->allows('update', $activeProduct));
        $this->assertSame($canChangeStatus, $gate->allows('archive', $activeProduct));
        $this->assertSame($canChangeStatus, $gate->allows('reactivate', $archivedProduct));
        $this->assertFalse($gate->allows('delete', $activeProduct));
        $this->assertFalse($gate->allows('forceDelete', $archivedProduct));
    }

    public function test_lifecycle_policy_uses_persisted_role_without_mutating_actor(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create();
        $currentActor = $actor->fresh();
        $currentActor->role = UserRole::Manager;
        $currentActor->save();

        $this->assertFalse(Gate::forUser($actor)->allows('archive', $product));
        $this->assertFalse(Gate::forUser($actor)->allows('reactivate', $product));
        $this->assertSame(UserRole::Admin, $actor->role);
    }

    public function test_non_persisted_administrator_has_no_lifecycle_permissions(): void
    {
        $actor = User::factory()->make(['role' => UserRole::Admin]);
        $product = Product::factory()->create();

        $this->assertFalse(Gate::forUser($actor)->allows('archive', $product));
        $this->assertFalse(Gate::forUser($actor)->allows('reactivate', $product));
    }

    private function changeStatus(string $operation, User $actor, Product $product): void
    {
        if ($operation === 'archive') {
            (new ArchiveProduct)->handle($actor, $product);
        } else {
            (new ReactivateProduct)->handle($actor, $product);
        }
    }
}
