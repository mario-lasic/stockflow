<?php

use App\Models\Supplier;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Suppliers')] class extends Component {
    use WithPagination;

    public string $search = '';
    public string $statusFilter = 'all';

    public function mount(): void
    {
        Gate::authorize('viewAny', Supplier::class);
    }

    #[Computed]
    public function suppliers(): LengthAwarePaginator
    {
        Gate::authorize('viewAny', Supplier::class);

        $query = Supplier::query();
        $term = trim($this->search);

        if ($term !== '') {
            if (str_contains($term, "\0")) {
                $query->whereRaw('1 = 0');
            } else {
                $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $query->whereRaw("(name ILIKE ? ESCAPE '!' OR contact_name ILIKE ? ESCAPE '!' OR email ILIKE ? ESCAPE '!')", [$pattern, $pattern, $pattern]);
            }
        }

        match ($this->statusFilter) {
            'all' => null,
            'active' => $query->where('is_active', true),
            'archived' => $query->where('is_active', false),
            default => $query->whereRaw('1 = 0'),
        };

        return $query->orderBy('name')->orderBy('id')->paginate(15);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        Gate::authorize('viewAny', Supplier::class);

        $this->reset('search', 'statusFilter');
        $this->resetPage();
    }
};
?>

<section class="w-full space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Suppliers') }}</flux:heading>
            <flux:subheading>{{ __('Shared supplier contacts for all warehouses.') }}</flux:subheading>
        </div>
        @can('create', \App\Models\Supplier::class)
            <flux:button variant="primary" icon="plus" :href="route('suppliers.create')" data-test="create-supplier" wire:navigate>{{ __('Create supplier') }}</flux:button>
        @endcan
    </div>

    @if (session('supplier_status'))
        <div role="status" class="rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-800 dark:bg-green-950/30 dark:text-green-300">
            {{ session('supplier_status') }}
        </div>
    @endif

    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <div class="border-b border-zinc-200 p-4 sm:p-6 dark:border-zinc-700">
            <flux:heading size="lg">{{ __('Supplier directory') }}</flux:heading>
            <flux:subheading>{{ trans_choice(':count supplier|:count suppliers', $this->suppliers->total(), ['count' => $this->suppliers->total()]) }}</flux:subheading>
        </div>
        <div class="grid gap-3 border-b border-zinc-200 p-4 sm:p-6 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_auto] lg:items-end dark:border-zinc-700">
            <flux:input wire:model.live.debounce.300ms="search" :label="__('Search')" icon="magnifying-glass" :placeholder="__('Name, contact or email')"/>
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
                        <th scope="col" class="px-4 py-3 font-medium sm:px-6">{{ __('Name') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Contact') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Email') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Phone') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                        <th scope="col" class="px-4 py-3 text-right font-medium sm:px-6">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @forelse ($this->suppliers as $supplier)
                        <tr wire:key="supplier-{{ $supplier->id }}" data-test="supplier-{{ $supplier->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/40">
                            <td class="min-w-40 break-words px-4 py-4 font-medium sm:px-6">{{ $supplier->name }}</td>
                            <td class="px-4 py-4">{{ $supplier->contact_name ?? '—' }}</td>
                            <td class="break-all px-4 py-4">{{ $supplier->email ?? '—' }}</td>
                            <td class="whitespace-nowrap px-4 py-4">{{ $supplier->phone ?? '—' }}</td>
                            <td class="px-4 py-4"><flux:badge size="sm" :color="$supplier->is_active ? 'green' : 'zinc'">{{ $supplier->is_active ? __('Active') : __('Archived') }}</flux:badge></td>
                            <td class="px-4 py-4 sm:px-6">
                                <div class="flex justify-end gap-2 whitespace-nowrap">
                                    <flux:button size="sm" variant="ghost" :href="route('suppliers.show', $supplier)" wire:navigate>{{ __('View') }}</flux:button>
                                    @can('update', $supplier)
                                        <flux:button size="sm" variant="ghost" :href="route('suppliers.edit', $supplier)" data-test="edit-supplier-{{ $supplier->id }}" wire:navigate>{{ __('Edit') }}</flux:button>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-6 py-12 text-center"><flux:heading>{{ __('No suppliers found') }}</flux:heading><flux:subheading>{{ trim($search) !== '' || $statusFilter !== 'all' ? __('No suppliers match your filters.') : __('The shared supplier directory is empty.') }}</flux:subheading></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($this->suppliers->hasPages())
            <div class="border-t border-zinc-200 p-4 dark:border-zinc-700">{{ $this->suppliers->links() }}</div>
        @endif
    </div>
</section>
