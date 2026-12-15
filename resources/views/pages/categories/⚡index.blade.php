<?php

use App\Models\Category;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Categories')] class extends Component {
    use WithPagination;

    public function mount(): void
    {
        Gate::authorize('viewAny', Category::class);
    }

    #[Computed]
    public function categories(): LengthAwarePaginator
    {
        Gate::authorize('viewAny', Category::class);

        return Category::query()->withCount('products')->orderBy('name')->orderBy('id')->paginate(15);
    }
};
?>

<section class="w-full space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Categories') }}</flux:heading>
            <flux:subheading>{{ __('Shared classification for the product catalog.') }}</flux:subheading>
        </div>
        <div class="flex flex-wrap gap-2">
            <flux:button :href="route('products.index')" wire:navigate>{{ __('Products') }}</flux:button>
            @can('create', \App\Models\Category::class)
                <flux:button variant="primary" icon="plus" :href="route('categories.create')" data-test="create-category" wire:navigate>{{ __('Create category') }}</flux:button>
            @endcan
        </div>
    </div>
    @if (session('category_status'))
        <div role="status" class="rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-800 dark:bg-green-950/30 dark:text-green-300">{{ session('category_status') }}</div>
    @endif
    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-zinc-200 bg-zinc-50 text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-zinc-400">
                    <tr>
                        <th scope="col" class="px-4 py-3 font-medium sm:px-6">{{ __('Name') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Products') }}</th>
                        <th scope="col" class="px-4 py-3 text-right font-medium sm:px-6">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @forelse ($this->categories as $category)
                        <tr wire:key="category-{{ $category->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/40">
                            <td class="break-words px-4 py-4 font-medium sm:px-6">{{ $category->name }}</td>
                            <td class="px-4 py-4">{{ $category->products_count }}</td>
                            <td class="px-4 py-4 text-right sm:px-6">
                                @can('update', $category)
                                    <flux:button size="sm" variant="ghost" :href="route('categories.edit', $category)" data-test="edit-category-{{ $category->id }}" wire:navigate>{{ __('Rename') }}</flux:button>
                                @else
                                    <span class="text-zinc-400">—</span>
                                @endcan
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="px-6 py-12 text-center"><flux:heading>{{ __('No categories found') }}</flux:heading><flux:subheading>{{ __('Categories are maintained by administrators.') }}</flux:subheading></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($this->categories->hasPages())
            <div class="border-t border-zinc-200 p-4 dark:border-zinc-700">{{ $this->categories->links() }}</div>
        @endif
    </div>
</section>
