<?php

namespace Tests\Feature\Products;

use App\Actions\Categories\CreateCategory;
use App\Actions\Categories\UpdateCategory;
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

class CategoryManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_create_category(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);

        $category = (new CreateCategory)->handle($actor, 'Components');

        $this->assertDatabaseHas('categories', ['id' => $category->id, 'name' => 'Components']);
    }

    public function test_administrator_can_rename_category_without_breaking_product_relation(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $category = Category::factory()->create(['name' => 'Components']);
        $product = Product::factory()->for($category)->create();

        $updated = (new UpdateCategory)->handle($actor, $category, 'Spare Parts');

        $this->assertSame($category->id, $updated->id);
        $this->assertSame('Spare Parts', $product->fresh()->category->name);
        $this->assertDatabaseCount('categories', 1);
        $this->assertFalse(Gate::forUser($actor)->allows('delete', $updated));
    }

    public function test_category_can_keep_its_existing_name(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $category = Category::factory()->create(['name' => 'Components']);

        $updated = (new UpdateCategory)->handle($actor, $category, 'Components');

        $this->assertSame($category->id, $updated->id);
        $this->assertDatabaseCount('categories', 1);
    }

    public static function invalidNames(): array
    {
        return [
            'blank' => ['   '],
            'too long' => [str_repeat('A', 101)],
            'duplicate' => ['Existing category'],
        ];
    }

    #[DataProvider('invalidNames')]
    public function test_invalid_name_is_rejected_for_creation_and_update(string $name): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        Category::factory()->create(['name' => 'Existing category']);
        $category = Category::factory()->create(['name' => 'Original category']);

        try {
            (new CreateCategory)->handle($actor, $name);
            $this->fail('Expected ValidationException for creation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('name', $exception->errors());
            $this->assertDatabaseCount('categories', 2);
        }

        try {
            (new UpdateCategory)->handle($actor, $category, $name);
            $this->fail('Expected ValidationException for update.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('name', $exception->errors());
            $this->assertSame('Original category', $category->fresh()->name);
        }
    }

    public static function deniedActors(): array
    {
        return [
            'manager' => [UserRole::Manager, true, true],
            'operator' => [UserRole::Operator, true, true],
            'inactive administrator' => [UserRole::Admin, false, true],
            'unverified administrator' => [UserRole::Admin, true, false],
        ];
    }

    #[DataProvider('deniedActors')]
    public function test_only_eligible_administrator_can_manage_categories(UserRole $role, bool $active, bool $verified): void
    {
        $actor = User::factory()->create(['role' => $role, 'is_active' => $active, 'email_verified_at' => $verified ? now() : null]);
        $category = Category::factory()->create(['name' => 'Original category']);

        try {
            (new CreateCategory)->handle($actor, 'New category');
            $this->fail('Expected AuthorizationException for creation.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('categories', 1);
        }

        try {
            (new UpdateCategory)->handle($actor, $category, 'Updated category');
            $this->fail('Expected AuthorizationException for update.');
        } catch (AuthorizationException) {
            $this->assertSame('Original category', $category->fresh()->name);
        }
    }

    public function test_stale_administrator_cannot_rename_category_after_demotion(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $category = Category::factory()->create(['name' => 'Original category']);
        User::query()->whereKey($actor->id)->update(['role' => UserRole::Manager]);

        try {
            (new UpdateCategory)->handle($actor, $category, 'Denied update');
            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertSame('Original category', $category->fresh()->name);
        }
        $this->assertFalse(Gate::forUser($actor)->allows('create', Category::class));
    }
}
