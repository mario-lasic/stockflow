<?php

namespace Tests\Feature\Products;

use App\Actions\Products\CreateProduct;
use App\Actions\Products\UpdateProduct;
use App\Enums\UnitOfMeasurement;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProductManagementTest extends TestCase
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
    public function test_catalog_editor_can_create_product_without_warehouse_assignment(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $category = Category::factory()->create();
        $description = str_repeat('Industrial component. ', 20);

        $product = (new CreateProduct)->handle($actor, $category->id, ' din.912_m8 ', 'Socket screw', $description, 'pcs');

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'category_id' => $category->id,
            'sku' => 'DIN.912_M8',
            'name' => 'Socket screw',
            'description' => $description,
            'unit' => 'pcs',
            'is_active' => true,
        ]);
        $this->assertSame(UnitOfMeasurement::Piece, $product->unit);
    }

    #[DataProvider('editors')]
    public function test_catalog_editor_can_update_product_without_changing_identity_or_status(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $product = Product::factory()->create(['sku' => 'PRD-001', 'is_active' => false]);
        $category = Category::factory()->create();
        $product->sku = 'UNAUTHORIZED';
        $product->is_active = true;

        $updated = (new UpdateProduct)->handle($actor, $product, $category->id, 'Updated product', null, 'kg');

        $this->assertSame($product->id, $updated->id);
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'category_id' => $category->id,
            'sku' => 'PRD-001',
            'name' => 'Updated product',
            'description' => null,
            'unit' => 'kg',
            'is_active' => false,
        ]);
        $this->assertDatabaseCount('products', 1);
    }

    public static function productStatuses(): array
    {
        return ['active' => [true], 'archived' => [false]];
    }

    #[DataProvider('productStatuses')]
    public function test_duplicate_canonical_sku_is_rejected_across_categories(bool $active): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        Product::factory()->create(['sku' => 'PRD-001', 'is_active' => $active]);
        $category = Category::factory()->create();

        try {
            (new CreateProduct)->handle($actor, $category->id, ' prd-001 ', 'Duplicate', null, 'pcs');
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('sku', $exception->errors());
        }

        $this->assertDatabaseCount('products', 1);
    }

    public static function invalidProductData(): array
    {
        return [
            'blank SKU' => [['sku' => '   '], 'sku'],
            'internal whitespace' => [['sku' => 'PRD 001'], 'sku'],
            'unsupported punctuation' => [['sku' => 'PRD/001'], 'sku'],
            'non-ASCII SKU' => [['sku' => 'ČELIK'], 'sku'],
            'NUL in SKU' => [['sku' => "\0PRD-001"], 'sku'],
            'oversized SKU' => [['sku' => str_repeat('A', 65)], 'sku'],
            'blank name' => [['name' => '   '], 'name'],
            'oversized name' => [['name' => str_repeat('A', 256)], 'name'],
            'unknown unit' => [['unit' => 'box'], 'unit'],
            'missing unit' => [['unit' => ''], 'unit'],
            'unknown category' => [['category_id' => 0], 'category_id'],
        ];
    }

    #[DataProvider('invalidProductData')]
    public function test_creation_rejects_invalid_data(array $overrides, string $field): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $category = Category::factory()->create();
        $data = array_replace([
            'category_id' => $category->id,
            'sku' => 'PRD-001',
            'name' => 'Product',
            'unit' => 'pcs',
        ], $overrides);

        try {
            (new CreateProduct)->handle($actor, $data['category_id'], $data['sku'], $data['name'], null, $data['unit']);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }

        $this->assertDatabaseCount('products', 0);
    }

    public static function invalidUpdateData(): array
    {
        return [
            'blank name' => [['name' => ' '], 'name'],
            'oversized name' => [['name' => str_repeat('A', 256)], 'name'],
            'unknown unit' => [['unit' => 'box'], 'unit'],
            'unknown category' => [['category_id' => 0], 'category_id'],
        ];
    }

    #[DataProvider('invalidUpdateData')]
    public function test_update_rejects_invalid_data_without_partial_changes(array $overrides, string $field): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $product = Product::factory()->create();
        $original = $product->fresh()->getAttributes();
        $data = array_replace(['category_id' => $product->category_id, 'name' => 'Updated product', 'unit' => 'm'], $overrides);

        try {
            (new UpdateProduct)->handle($actor, $product, $data['category_id'], $data['name'], null, $data['unit']);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }

        $this->assertSame($original, $product->fresh()->getAttributes());
    }

    public static function deniedEditors(): array
    {
        return [
            'operator' => [UserRole::Operator, true, true],
            'inactive administrator' => [UserRole::Admin, false, true],
            'inactive manager' => [UserRole::Manager, false, true],
            'unverified administrator' => [UserRole::Admin, true, false],
            'unverified manager' => [UserRole::Manager, true, false],
        ];
    }

    #[DataProvider('deniedEditors')]
    public function test_ineligible_actor_cannot_create_or_update_product(UserRole $role, bool $active, bool $verified): void
    {
        $actor = User::factory()->create(['role' => $role, 'is_active' => $active, 'email_verified_at' => $verified ? now() : null]);
        $product = Product::factory()->create();
        $original = $product->fresh()->getAttributes();

        try {
            (new CreateProduct)->handle($actor, $product->category_id, 'NEW-001', 'New product', null, 'pcs');
            $this->fail('Expected AuthorizationException for creation.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('products', 1);
        }

        try {
            (new UpdateProduct)->handle($actor, $product, $product->category_id, 'Updated product', null, 'kg');
            $this->fail('Expected AuthorizationException for update.');
        } catch (AuthorizationException) {
            $this->assertSame($original, $product->fresh()->getAttributes());
        }
    }

    public function test_stale_manager_cannot_edit_after_demotion(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $product = Product::factory()->create();
        $original = $product->fresh()->getAttributes();
        User::query()->whereKey($actor->id)->update(['role' => UserRole::Operator]);

        try {
            (new UpdateProduct)->handle($actor, $product, $product->category_id, 'Denied update', null, 'l');
            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertSame($original, $product->fresh()->getAttributes());
        }
        $this->assertFalse(Gate::forUser($actor)->allows('create', Product::class));
    }

    public static function readers(): array
    {
        return [
            'administrator' => [UserRole::Admin],
            'manager' => [UserRole::Manager],
            'operator' => [UserRole::Operator],
        ];
    }

    #[DataProvider('readers')]
    public function test_eligible_users_can_view_shared_catalog_without_assignments(UserRole $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $product = Product::factory()->create();
        $archived = Product::factory()->create(['is_active' => false]);

        $this->assertTrue(Gate::forUser($actor)->allows('viewAny', Product::class));
        $this->assertTrue(Gate::forUser($actor)->allows('view', $product));
        $this->assertTrue(Gate::forUser($actor)->allows('view', $archived));
        $this->assertTrue(Gate::forUser($actor)->allows('viewAny', Category::class));
        $this->assertFalse(Gate::forUser($actor)->allows('delete', $product));
    }

    public function test_deactivated_user_cannot_view_catalog_using_stale_actor(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $product = Product::factory()->create();
        User::query()->whereKey($actor->id)->update(['is_active' => false]);

        $this->assertFalse(Gate::forUser($actor)->allows('viewAny', Product::class));
        $this->assertFalse(Gate::forUser($actor)->allows('view', $product));
        $this->assertFalse(Gate::forUser($actor)->allows('viewAny', Category::class));
    }
}
