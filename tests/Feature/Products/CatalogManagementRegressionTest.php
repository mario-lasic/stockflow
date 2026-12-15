<?php

namespace Tests\Feature\Products;

use App\Actions\Products\CreateProduct;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CatalogManagementRegressionTest extends TestCase
{
    use RefreshDatabase;

    public static function validSkus(): array
    {
        return [
            'leading separator' => ['_PRD'],
            'trailing separator' => ['PRD.'],
            'consecutive separators' => ['PRD--001'],
            'single permitted character' => ['-'],
        ];
    }

    #[DataProvider('validSkus')]
    public function test_creation_accepts_every_canonical_sku_shape(string $sku): void
    {
        $actor = User::factory()->create(['role' => UserRole::Manager]);
        $category = Category::factory()->create();

        $product = (new CreateProduct)->handle($actor, $category->id, $sku, 'Product', null, 'pcs');

        $this->assertDatabaseHas('products', ['id' => $product->id, 'sku' => $sku]);
    }

    public static function revokedAdministrators(): array
    {
        return [
            'demoted' => [['role' => UserRole::Manager->value]],
            'deactivated' => [['is_active' => false]],
            'unverified' => [['email_verified_at' => null]],
        ];
    }

    #[DataProvider('revokedAdministrators')]
    public function test_category_policy_rechecks_current_administrator_authority(array $changes): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $category = Category::factory()->create();
        User::query()->whereKey($actor->id)->update($changes);

        $this->assertFalse(Gate::forUser($actor)->allows('create', Category::class));
        $this->assertFalse(Gate::forUser($actor)->allows('update', $category));
    }

    public function test_non_persisted_administrator_has_no_catalog_permissions(): void
    {
        $actor = User::factory()->make(['role' => UserRole::Admin, 'is_active' => true, 'email_verified_at' => now()]);
        $product = Product::factory()->create();
        $category = $product->category;

        $this->assertFalse(Gate::forUser($actor)->allows('viewAny', Category::class));
        $this->assertFalse(Gate::forUser($actor)->allows('view', $category));
        $this->assertFalse(Gate::forUser($actor)->allows('create', Category::class));
        $this->assertFalse(Gate::forUser($actor)->allows('update', $category));
        $this->assertFalse(Gate::forUser($actor)->allows('viewAny', Product::class));
        $this->assertFalse(Gate::forUser($actor)->allows('view', $product));
        $this->assertFalse(Gate::forUser($actor)->allows('create', Product::class));
        $this->assertFalse(Gate::forUser($actor)->allows('update', $product));
    }
}
