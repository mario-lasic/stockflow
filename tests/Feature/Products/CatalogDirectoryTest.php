<?php

namespace Tests\Feature\Products;

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CatalogDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public static function permissions(): array
    {
        $cases = [];

        foreach ([UserRole::Admin, UserRole::Manager, UserRole::Operator] as $role) {
            foreach (['products.index', 'products.show', 'products.create', 'products.edit', 'categories.index', 'categories.create', 'categories.edit'] as $page) {
                $status = match ($page) {
                    'products.create', 'products.edit' => $role === UserRole::Operator ? 403 : 200,
                    'categories.create', 'categories.edit' => $role === UserRole::Admin ? 200 : 403,
                    default => 200,
                };
                $cases[$role->value.' '.$page] = [$role, $page, $status];
            }
        }

        return $cases;
    }

    #[DataProvider('permissions')]
    public function test_catalog_route_permissions(UserRole $role, string $page, int $status): void
    {
        $product = Product::factory()->create();
        $this->signIn($role);

        $parameters = match ($page) {
            'products.show', 'products.edit' => [$product],
            'categories.edit' => [$product->category],
            default => [],
        };

        $this->get(route($page, $parameters))->assertStatus($status);
    }

    public function test_guest_cannot_open_catalog(): void
    {
        $this->get(route('products.index'))->assertRedirect(route('login'));
        $this->get(route('categories.index'))->assertRedirect(route('login'));
    }

    public function test_catalog_is_shared_by_users_with_different_warehouse_assignments(): void
    {
        $product = Product::factory()->create([
            'sku' => 'SHARED-001',
            'name' => 'Carbide insert',
            'description' => 'Shared catalog description',
            'unit' => 'pcs',
        ]);
        $warehouses = Warehouse::factory()->count(2)->create();
        $first = User::factory()->create(['role' => UserRole::Operator]);
        $second = User::factory()->create(['role' => UserRole::Operator]);
        $first->warehouses()->attach($warehouses[0]);
        $second->warehouses()->attach($warehouses[1]);

        foreach ([$first, $second] as $actor) {
            $this->actingAsWithValidSession($actor);
            $this->get(route('products.index'))->assertOk()->assertSee('SHARED-001');
            $this->get(route('products.show', $product))->assertOk()->assertSee('Shared catalog description');
        }

        $this->assertDatabaseCount('products', 1);
    }

    public function test_operator_without_warehouse_assignments_can_read_catalog_but_sees_no_edit_controls(): void
    {
        $this->signIn(UserRole::Operator);
        $product = Product::factory()->create();

        Livewire::test('pages::products.index')
            ->assertSee($product->sku)
            ->assertDontSeeHtml('data-test="create-product"')
            ->assertDontSeeHtml('data-test="edit-product-'.$product->id.'"');

        Livewire::test('pages::categories.index')
            ->assertSee($product->category->name)
            ->assertDontSeeHtml('data-test="create-category"');
    }

    public function test_empty_catalog_and_category_directory_are_rendered(): void
    {
        $this->signIn(UserRole::Admin);

        Livewire::test('pages::products.index')->assertSee('No products found');
        Livewire::test('pages::categories.index')->assertSee('No categories found');
        Livewire::test('pages::products.create')->assertSee('A category must exist before a product can be created.');
    }

    public function test_administrator_can_create_and_rename_category(): void
    {
        $this->signIn(UserRole::Admin);

        Livewire::test('pages::categories.create')
            ->set('name', 'Components')
            ->call('createCategory')
            ->assertHasNoErrors()
            ->assertRedirect(route('categories.index'));

        $category = Category::query()->sole();

        Livewire::test('pages::categories.edit', ['category' => $category])
            ->set('name', 'Mechanical components')
            ->call('updateCategory')
            ->assertHasNoErrors()
            ->assertRedirect(route('categories.index'));

        $this->assertDatabaseHas('categories', ['id' => $category->id, 'name' => 'Mechanical components']);
        $this->assertDatabaseCount('categories', 1);
    }

    public function test_category_form_rejects_duplicate_name(): void
    {
        $this->signIn(UserRole::Admin);
        Category::factory()->create(['name' => 'Components']);

        Livewire::test('pages::categories.create')
            ->set('name', 'Components')
            ->call('createCategory')
            ->assertHasErrors(['name']);

        $this->assertDatabaseCount('categories', 1);
    }

    public function test_manager_can_create_and_edit_product_through_forms(): void
    {
        $this->signIn(UserRole::Manager);
        $first = Category::factory()->create();
        $second = Category::factory()->create();

        Livewire::test('pages::products.create')
            ->set('category_id', (string) $first->id)
            ->set('sku', ' prd-001 ')
            ->set('name', 'New product')
            ->set('description', 'Original description')
            ->set('unit', 'pcs')
            ->call('createProduct')
            ->assertHasNoErrors()
            ->assertRedirect(route('products.index'));

        $product = Product::query()->sole();
        $this->assertSame('PRD-001', $product->sku);
        $this->assertSame($first->id, $product->category_id);

        Livewire::test('pages::products.edit', ['product' => $product])
            ->assertSee('PRD-001')
            ->assertSet('category_id', (string) $first->id)
            ->assertSet('unit', 'pcs')
            ->set('category_id', (string) $second->id)
            ->set('name', 'Updated product')
            ->set('description', '')
            ->set('unit', 'kg')
            ->call('updateProduct')
            ->assertHasNoErrors()
            ->assertRedirect(route('products.index'));

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'category_id' => $second->id,
            'sku' => 'PRD-001',
            'name' => 'Updated product',
            'description' => null,
            'unit' => 'kg',
            'is_active' => true,
        ]);
    }

    public function test_product_form_displays_validation_errors(): void
    {
        $this->signIn(UserRole::Admin);
        $category = Category::factory()->create();

        Livewire::test('pages::products.create')
            ->call('createProduct')
            ->assertHasErrors(['category_id'])
            ->set('category_id', (string) $category->id)
            ->set('sku', 'BAD SKU')
            ->call('createProduct')
            ->assertHasErrors(['sku', 'name', 'unit']);

        $this->assertDatabaseCount('products', 0);
    }

    public function test_archived_product_sku_remains_reserved_in_creation_form(): void
    {
        $this->signIn(UserRole::Admin);
        $product = Product::factory()->create(['sku' => 'RESERVED-001', 'is_active' => false]);

        Livewire::test('pages::products.create')
            ->set('category_id', (string) $product->category_id)
            ->set('sku', ' reserved-001 ')
            ->set('name', 'Duplicate product')
            ->set('unit', 'pcs')
            ->call('createProduct')
            ->assertHasErrors(['sku']);

        $this->assertDatabaseCount('products', 1);
    }

    public function test_product_edit_target_is_locked(): void
    {
        $this->signIn(UserRole::Admin);
        $product = Product::factory()->create();
        $other = Product::factory()->create();
        $component = Livewire::test('pages::products.edit', ['product' => $product]);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $component->set('productId', $other->id);
    }

    public function test_category_edit_target_is_locked(): void
    {
        $this->signIn(UserRole::Admin);
        $category = Category::factory()->create();
        $other = Category::factory()->create();
        $component = Livewire::test('pages::categories.edit', ['category' => $category]);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $component->set('categoryId', $other->id);
    }

    public function test_open_product_edit_form_cannot_save_after_manager_is_demoted(): void
    {
        $actor = $this->signIn(UserRole::Manager);
        $product = Product::factory()->create();
        $original = $product->fresh()->getAttributes();
        $component = Livewire::test('pages::products.edit', ['product' => $product])->set('name', 'Unauthorized change');

        $actor->role = UserRole::Operator;
        $actor->save();
        $this->actingAsWithValidSession($actor->fresh());

        $component->call('updateProduct')->assertForbidden();
        $this->assertSame($original, $product->fresh()->getAttributes());
    }

    public function test_open_category_edit_form_cannot_save_after_admin_is_demoted(): void
    {
        $actor = $this->signIn(UserRole::Admin);
        $category = Category::factory()->create();
        $original = $category->name;
        $component = Livewire::test('pages::categories.edit', ['category' => $category])->set('name', 'Unauthorized change');

        $actor->role = UserRole::Manager;
        $actor->save();
        $this->actingAsWithValidSession($actor->fresh());

        $component->call('updateCategory')->assertForbidden();
        $this->assertSame($original, $category->fresh()->name);
    }

    private function signIn(UserRole $role): User
    {
        $actor = User::factory()->create(['role' => $role]);
        $this->actingAsWithValidSession($actor);

        return $actor;
    }
}
