<?php

use App\Models\Product;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Products')] class extends Component {
    use WithPagination;

    public function mount(): void
    {
        Gate::authorize('viewAny', Product::class);
    }

    #[Computed]
    public function products(): LengthAwarePaginator
    {
        Gate::authorize('viewAny', Product::class);

        return Product::query()->with('category')->orderBy('sku')->paginate(15);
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
                        <tr><td colspan="6" class="px-6 py-12 text-center"><flux:heading>{{ __('No products found') }}</flux:heading><flux:subheading>{{ __('The shared catalog is empty.') }}</flux:subheading></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($this->products->hasPages())
            <div class="border-t border-zinc-200 p-4 dark:border-zinc-700">{{ $this->products->links() }}</div>
        @endif
    </div>
</section>
