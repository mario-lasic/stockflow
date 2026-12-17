<?php

namespace Tests\Feature\Products;

use App\Enums\UserRole;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProductLifecycleUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_archive_and_reactivate_from_product_details(): void
    {
        $this->signIn(UserRole::Admin);
        $product = Product::factory()->create(['sku' => 'LIFECYCLE-UI-001']);

        Livewire::test('pages::products.show', ['product' => $product])
            ->assertSeeHtml('data-test="archive-product"')
            ->assertDontSeeHtml('data-test="reactivate-product"')
            ->call('archiveProduct')
            ->assertRedirect(route('products.show', $product));

        $this->assertFalse($product->fresh()->is_active);

        Livewire::test('pages::products.show', ['product' => $product->fresh()])
            ->assertSee('Archived')
            ->assertSeeHtml('data-test="reactivate-product"')
            ->assertDontSeeHtml('data-test="archive-product"')
            ->call('reactivateProduct')
            ->assertRedirect(route('products.show', $product));

        $this->assertTrue($product->fresh()->is_active);
        $this->assertSame('LIFECYCLE-UI-001', $product->fresh()->sku);

        Livewire::test('pages::products.show', ['product' => $product->fresh()])
            ->assertSee('Active')
            ->assertSeeHtml('data-test="archive-product"')
            ->assertDontSeeHtml('data-test="reactivate-product"');
    }

    public static function deniedPersonas(): array
    {
        return [
            'manager / active' => [UserRole::Manager, true],
            'manager / archived' => [UserRole::Manager, false],
            'operator / active' => [UserRole::Operator, true],
            'operator / archived' => [UserRole::Operator, false],
        ];
    }

    #[DataProvider('deniedPersonas')]
    public function test_lifecycle_controls_are_hidden_from_non_administrators(UserRole $role, bool $isActive): void
    {
        $this->signIn($role);
        $product = Product::factory()->create(['is_active' => $isActive]);

        $component = Livewire::test('pages::products.show', ['product' => $product])
            ->assertSee($product->sku)
            ->assertDontSeeHtml('data-test="archive-product"')
            ->assertDontSeeHtml('data-test="reactivate-product"');

        if ($role === UserRole::Manager) {
            $component->assertSee('Edit product');
        } else {
            $component->assertDontSee('Edit product');
        }
    }

    public static function deniedCalls(): array
    {
        $cases = [];

        foreach (self::deniedPersonas() as $label => [$role, $isActive]) {
            foreach (['archiveProduct', 'reactivateProduct'] as $method) {
                $cases[$label.' / '.$method] = [$role, $isActive, $method];
            }
        }

        return $cases;
    }

    #[DataProvider('deniedCalls')]
    public function test_non_administrator_cannot_invoke_lifecycle_action_directly(UserRole $role, bool $isActive, string $method): void
    {
        $this->signIn($role);
        $product = Product::factory()->create(['is_active' => $isActive]);
        $original = $product->fresh()->getAttributes();

        Livewire::test('pages::products.show', ['product' => $product])
            ->call($method)
            ->assertForbidden();

        $this->assertSame($original, $product->fresh()->getAttributes());
    }

    public static function lifecycleCalls(): array
    {
        return [
            'archive' => ['archiveProduct', true],
            'reactivate' => ['reactivateProduct', false],
        ];
    }

    #[DataProvider('lifecycleCalls')]
    public function test_open_product_details_cannot_change_status_after_administrator_is_demoted(string $method, bool $isActive): void
    {
        $actor = $this->signIn(UserRole::Admin);
        $product = Product::factory()->create(['is_active' => $isActive]);
        $original = $product->fresh()->getAttributes();
        $component = Livewire::test('pages::products.show', ['product' => $product]);

        $actor->role = UserRole::Manager;
        $actor->save();
        $this->actingAsWithValidSession($actor->fresh());

        $component->call($method)->assertForbidden();

        $this->assertSame($original, $product->fresh()->getAttributes());
    }

    public function test_product_lifecycle_target_cannot_be_changed_by_client(): void
    {
        $this->signIn(UserRole::Admin);
        $product = Product::factory()->create();
        $other = Product::factory()->create();
        $component = Livewire::test('pages::products.show', ['product' => $product]);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $component->set('productId', $other->id);
    }

    private function signIn(UserRole $role): User
    {
        $actor = User::factory()->create(['role' => $role]);
        $this->actingAsWithValidSession($actor);

        return $actor;
    }
}
