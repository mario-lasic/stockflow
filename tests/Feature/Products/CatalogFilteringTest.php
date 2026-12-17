<?php

namespace Tests\Feature\Products;

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CatalogFilteringTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_finds_sku_across_pages_for_operator_without_warehouse_assignments(): void
    {
        $this->signInOperator();
        $this->createProductsAcrossPages();

        $component = Livewire::test('pages::products.index')
            ->assertSee('PART-001')
            ->assertSee('PART-015')
            ->assertDontSee('PART-016');

        $component->call('nextPage')
            ->assertSee('PART-016')
            ->assertDontSee('PART-001');

        $component->set('search', ' part-001 ')
            ->assertSee('PART-001')
            ->assertDontSee('PART-016');

        $component->set('search', 'part-016')
            ->assertSee('PART-016')
            ->assertDontSee('PART-001');
    }

    public function test_search_matches_product_name_case_insensitively(): void
    {
        $this->signInOperator();
        Product::factory()->create(['sku' => 'BEARING-001', 'name' => 'Precision Ball Bearing']);
        Product::factory()->create(['sku' => 'INSERT-001', 'name' => 'Carbide Insert']);

        Livewire::test('pages::products.index')
            ->set('search', 'ball bearing')
            ->assertSee('BEARING-001')
            ->assertDontSee('INSERT-001');
    }

    public function test_category_filter_limits_results_to_selected_category(): void
    {
        $this->signInOperator();
        $first = Category::factory()->create(['name' => 'Components']);
        $second = Category::factory()->create(['name' => 'Tools']);
        Product::factory()->create(['category_id' => $first->id, 'sku' => 'CMP-001']);
        Product::factory()->create(['category_id' => $second->id, 'sku' => 'TLS-001']);

        Livewire::test('pages::products.index')
            ->set('categoryFilter', (string) $first->id)
            ->assertSee('CMP-001')
            ->assertDontSee('TLS-001')
            ->set('categoryFilter', (string) $second->id)
            ->assertSee('TLS-001')
            ->assertDontSee('CMP-001');
    }

    public static function statuses(): array
    {
        return [
            'all' => ['all', true, true],
            'active' => ['active', true, false],
            'archived' => ['archived', false, true],
        ];
    }

    #[DataProvider('statuses')]
    public function test_status_filter_displays_correct_products(string $status, bool $showActive, bool $showArchived): void
    {
        $this->signInOperator();
        Product::factory()->create(['sku' => 'AVAILABLE-001', 'is_active' => true]);
        Product::factory()->create(['sku' => 'RETIRED-001', 'is_active' => false]);

        $component = Livewire::test('pages::products.index')->set('statusFilter', $status);

        if ($showActive) {
            $component->assertSee('AVAILABLE-001');
        } else {
            $component->assertDontSee('AVAILABLE-001');
        }

        if ($showArchived) {
            $component->assertSee('RETIRED-001');
        } else {
            $component->assertDontSee('RETIRED-001');
        }
    }

    public function test_combined_filters_show_no_results_and_can_be_cleared(): void
    {
        $this->signInOperator();
        $first = Category::factory()->create(['name' => 'Components']);
        $second = Category::factory()->create(['name' => 'Tools']);
        Product::factory()->create(['category_id' => $first->id, 'sku' => 'PART-001', 'is_active' => true]);
        Product::factory()->create(['category_id' => $first->id, 'sku' => 'PART-002', 'is_active' => false]);
        Product::factory()->create(['category_id' => $second->id, 'sku' => 'PART-003', 'is_active' => true]);
        Product::factory()->create(['category_id' => $first->id, 'sku' => 'OTHER-001', 'name' => 'Carbide insert', 'is_active' => true]);

        Livewire::test('pages::products.index')
            ->set('search', 'PART-')
            ->set('categoryFilter', (string) $first->id)
            ->set('statusFilter', 'active')
            ->assertSee('PART-001')
            ->assertDontSee('PART-002')
            ->assertDontSee('PART-003')
            ->assertDontSee('OTHER-001')
            ->set('search', 'NOT-FOUND-999')
            ->assertSee('No products found')
            ->assertSee('No products match your filters.')
            ->call('clearFilters')
            ->assertSet('search', '')
            ->assertSet('categoryFilter', '')
            ->assertSet('statusFilter', 'all')
            ->assertSee('PART-001')
            ->assertSee('PART-002')
            ->assertSee('PART-003')
            ->assertSee('OTHER-001');
    }

    public static function literalSearchTerms(): array
    {
        return [
            'underscore' => ['SKU_', 'SKU_001', 'SKUX001', 'Fastener', 'Fastener'],
            'percent' => ['50%', 'PCT-001', 'PCT-002', '50% concentrate', '500 concentrate'],
        ];
    }

    #[DataProvider('literalSearchTerms')]
    public function test_search_treats_sql_wildcards_as_literal_characters(string $term, string $matchingSku, string $otherSku, string $matchingName, string $otherName): void
    {
        $this->signInOperator();
        Product::factory()->create(['sku' => $matchingSku, 'name' => $matchingName]);
        Product::factory()->create(['sku' => $otherSku, 'name' => $otherName]);

        Livewire::test('pages::products.index')
            ->set('search', $term)
            ->assertSee($matchingSku)
            ->assertDontSee($otherSku);
    }

    public static function filterProperties(): array
    {
        return [
            'search' => ['search'],
            'category' => ['categoryFilter'],
            'status' => ['statusFilter'],
        ];
    }

    #[DataProvider('filterProperties')]
    public function test_changing_any_filter_resets_pagination(string $property): void
    {
        $this->signInOperator();
        $category = $this->createProductsAcrossPages();
        $value = match ($property) {
            'search' => 'PART-',
            'categoryFilter' => (string) $category->id,
            'statusFilter' => 'active',
        };

        Livewire::test('pages::products.index')
            ->call('nextPage')
            ->assertSee('PART-016')
            ->assertDontSee('PART-001')
            ->set($property, $value)
            ->assertSee('PART-001')
            ->assertDontSee('PART-016');
    }

    private function createProductsAcrossPages(): Category
    {
        $category = Category::factory()->create();

        foreach (range(1, 16) as $number) {
            Product::factory()->create([
                'category_id' => $category->id,
                'sku' => sprintf('PART-%03d', $number),
                'name' => 'Part '.$number,
                'is_active' => true,
            ]);
        }

        return $category;
    }

    private function signInOperator(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Operator]);
        $this->actingAsWithValidSession($actor);
    }
}
