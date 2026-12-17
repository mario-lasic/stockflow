<?php

use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Products')] class extends Component {
    use WithPagination;

    public string $search = '';
    public string $categoryFilter = '';
    public string $statusFilter = 'all';

    public function mount(): void
    {
        Gate::authorize('viewAny', Product::class);
    }

    #[Computed]
    public function products(): LengthAwarePaginator
    {
        Gate::authorize('viewAny', Product::class);

        $query = Product::query()->with('category');
        $term = trim($this->search);

        if ($term !== '') {
            if (str_contains($term, "\0")) {
                $query->whereRaw('1 = 0');
            } else {
                $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $query->whereRaw("(sku ILIKE ? ESCAPE '!' OR name ILIKE ? ESCAPE '!')", [$pattern, $pattern]);
            }
        }

        if ($this->categoryFilter !== '') {
            $categoryId = filter_var($this->categoryFilter, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($categoryId === false) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('category_id', $categoryId);
            }
        }

        match ($this->statusFilter) {
            'all' => null,
            'active' => $query->where('is_active', true),
            'archived' => $query->where('is_active', false),
            default => $query->whereRaw('1 = 0'),
        };

        return $query->orderBy('sku')->paginate(15);
    }

    #[Computed]
    public function categories(): Collection
    {
        Gate::authorize('viewAny', Category::class);

        return Category::query()->orderBy('name')->get();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedCategoryFilter(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        Gate::authorize('viewAny', Product::class);

        $this->reset('search', 'categoryFilter', 'statusFilter');
        $this->resetPage();
    }
};
?>

<section class="w-full space-y-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Products') }}</flux:heading>
            <flux:subheading>{{ __('Shared product identities and base units for all warehouses.') }}</flux:subheading>
        </div>
        <div class="flex flex-wrap gap-2">
            <flux:button :href="route('categories.index')" wire:navigate>{{ __('Categories') }}</flux:button>
            @can('create', \App\Models\Product::class)
                <flux:button variant="primary" icon="plus" :href="route('products.create')" data-test="create-product" wire:navigate>{{ __('Create product') }}</flux:button>
            @endcan
        </div>
    </div>

    @if (session('product_status'))
        <div role="status" class="rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-800 dark:bg-green-950/30 dark:text-green-300">
            {{ session('product_status') }}
        </div>
    @endif

    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <div class="border-b border-zinc-200 p-4 sm:p-6 dark:border-zinc-700">
            <flux:heading size="lg">{{ __('Product directory') }}</flux:heading>
            <flux:subheading>{{ trans_choice(':count product|:count products', $this->products->total(), ['count' => $this->products->total()]) }}</flux:subheading>
        </div>
        <div class="grid gap-3 border-b border-zinc-200 p-4 sm:grid-cols-2 sm:p-6 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)_auto] lg:items-end dark:border-zinc-700">
            <flux:input wire:model.live.debounce.300ms="search" :label="__('Search')" icon="magnifying-glass" :placeholder="__('SKU or product name')"/>
            <flux:select wire:model.live="categoryFilter" :label="__('Category')">
                <flux:select.option value="">{{ __('All categories') }}</flux:select.option>
                @foreach ($this->categories as $category)
                    <flux:select.option :value="(string) $category->id">{{ $category->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="statusFilter" :label="__('Status')">
                <flux:select.option value="all">{{ __('All statuses') }}</flux:select.option>
                <flux:select.option value="active">{{ __('Active') }}</flux:select.option>
                <flux:select.option value="archived">{{ __('Archived') }}</flux:select.option>
            </flux:select>
            <flux:button variant="ghost" wire:click="clearFilters" wire:loading.attr="disabled">{{ __('Clear filters') }}</flux:button>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-zinc-200 bg-zinc-50 text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-zinc-400">
                    <tr>
                        <th scope="col" class="px-4 py-3 font-medium sm:px-6">{{ __('SKU') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Name') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Category') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Unit') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                        <th scope="col" class="px-4 py-3 text-right font-medium sm:px-6">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @forelse ($this->products as $product)
                        <tr wire:key="product-{{ $product->id }}" data-test="product-{{ $product->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/40">
                            <td class="px-4 py-4 sm:px-6"><span class="break-all rounded-md bg-zinc-100 px-2 py-1 font-mono text-xs font-medium dark:bg-zinc-800">{{ $product->sku }}</span></td>
                            <td class="min-w-40 break-words px-4 py-4 font-medium">{{ $product->name }}</td>
                            <td class="px-4 py-4">{{ $product->category->name }}</td>
                            <td class="px-4 py-4 font-mono">{{ $product->unit->value }}</td>
                            <td class="px-4 py-4"><flux:badge size="sm" :color="$product->is_active ? 'green' : 'zinc'">{{ $product->is_active ? __('Active') : __('Archived') }}</flux:badge></td>
                            <td class="px-4 py-4 sm:px-6">
                                <div class="flex justify-end gap-2 whitespace-nowrap">
                                    <flux:button size="sm" variant="ghost" :href="route('products.show', $product)" wire:navigate>{{ __('View') }}</flux:button>
                                    @can('update', $product)
                                        <flux:button size="sm" variant="ghost" :href="route('products.edit', $product)" data-test="edit-product-{{ $product->id }}" wire:navigate>{{ __('Edit') }}</flux:button>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-6 py-12 text-center"><flux:heading>{{ __('No products found') }}</flux:heading><flux:subheading>{{ trim($search) !== '' || $categoryFilter !== '' || $statusFilter !== 'all' ? __('No products match your filters.') : __('The shared catalog is empty.') }}</flux:subheading></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($this->products->hasPages())
            <div class="border-t border-zinc-200 p-4 dark:border-zinc-700">{{ $this->products->links() }}</div>
        @endif
    </div>
</section>
