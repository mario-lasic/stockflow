<?php

use App\Models\User;
use App\Models\Warehouse;
use App\Queries\Inventory\GetInventoryOverview;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Inventory')] class extends Component {
    use WithPagination;

    public string $search = '';
    public string $warehouseFilter = '';
    public string $warehouseSearch = '';
    public bool $lowStockOnly = false;

    public function mount(): void
    {
        Gate::authorize('viewAny', Warehouse::class);

        $warehouse = request()->query('warehouse', '');
        $this->warehouseFilter = is_string($warehouse) ? $warehouse : '';
    }

    public function hydrate(): void
    {
        Gate::authorize('viewAny', Warehouse::class);
    }

    #[Computed]
    public function rows(): LengthAwarePaginator
    {
        Gate::authorize('viewAny', Warehouse::class);
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return app(GetInventoryOverview::class)->handle(
            $actor,
            $this->selectedWarehouseId(),
            $this->search,
            $this->lowStockOnly,
            $this->getPage(),
        );
    }

    #[Computed]
    public function warehouseOptions(): Collection
    {
        Gate::authorize('viewAny', Warehouse::class);
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $query = Warehouse::query()->visibleTo($actor);
        $term = trim($this->warehouseSearch);

        if (str_contains($this->warehouseSearch, "\0")) {
            $query->whereRaw('1 = 0');
        } elseif ($term !== '') {
            $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(code ILIKE ? ESCAPE '!' OR name ILIKE ? ESCAPE '!')", [$pattern, $pattern]);
        }

        $options = $query->orderBy('code')->limit(50)->get();
        $id = $this->selectedWarehouseId();

        if ($id !== null && $id > 0 && ! $options->contains('id', $id)) {
            $selected = Warehouse::query()->visibleTo($actor)->find($id);

            if ($selected !== null) {
                $options->prepend($selected);
            }
        }

        return $options;
    }

    #[Computed]
    public function canConfigureMinimums(): bool
    {
        return Gate::allows('configureAnyMinimumStock', Warehouse::class);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedWarehouseFilter(): void
    {
        $this->resetPage();
    }

    public function updatedLowStockOnly(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        Gate::authorize('viewAny', Warehouse::class);

        $this->reset('search', 'warehouseFilter', 'warehouseSearch', 'lowStockOnly');
        $this->resetPage();
    }

    private function selectedWarehouseId(): ?int
    {
        if ($this->warehouseFilter === '') {
            return null;
        }

        $id = filter_var($this->warehouseFilter, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? -1 : $id;
    }
};
?>

<section class="w-full space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Inventory') }}</flux:heading>
            <flux:subheading>{{ __('Stock levels and minimum quantities across your accessible warehouses.') }}</flux:subheading>
        </div>
        @if ($this->canConfigureMinimums)
            <flux:button variant="primary" icon="plus" :href="route('inventory.minimums.select')" data-test="configure-minimum" wire:navigate>{{ __('Configure minimum') }}</flux:button>
        @endif
    </div>

    @if (session('inventory_status'))
        <div role="status" class="rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-800 dark:bg-green-950/30 dark:text-green-300">
            {{ session('inventory_status') }}
        </div>
    @endif

    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200 p-4 sm:p-6 dark:border-zinc-700">
            <div>
                <flux:heading size="lg">{{ __('Stock overview') }}</flux:heading>
                <flux:subheading>{{ trans_choice(':count product–warehouse pair|:count product–warehouse pairs', $this->rows->total(), ['count' => $this->rows->total()]) }}</flux:subheading>
            </div>
            <flux:checkbox wire:model.live="lowStockOnly" :label="__('Low stock only')"/>
        </div>
        <div class="space-y-3 border-b border-zinc-200 p-4 sm:p-6 dark:border-zinc-700">
            @if ($this->warehouseOptions->count() >= 50 || $warehouseSearch !== '')
                <flux:input wire:model.live.debounce.300ms="warehouseSearch" :label="__('Find a warehouse')" icon="magnifying-glass" :placeholder="__('Warehouse code or name')"/>
            @endif
            <div class="grid gap-3 lg:grid-cols-[minmax(0,2fr)_minmax(0,1.5fr)_auto] lg:items-end">
                <flux:input wire:model.live.debounce.300ms="search" :label="__('Search products')" icon="magnifying-glass" :placeholder="__('SKU or product name')"/>
                <flux:select wire:model.live="warehouseFilter" :label="__('Warehouse')">
                    <flux:select.option value="">{{ __('All accessible warehouses') }}</flux:select.option>
                    @foreach ($this->warehouseOptions as $warehouse)
                        <flux:select.option :value="(string) $warehouse->id">{{ $warehouse->code }} — {{ $warehouse->name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:button variant="ghost" wire:click="clearFilters" wire:loading.attr="disabled">{{ __('Clear filters') }}</flux:button>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-zinc-200 bg-zinc-50 text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-zinc-400">
                    <tr>
                        <th scope="col" class="px-4 py-3 font-medium sm:px-6">{{ __('Product') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Warehouse') }}</th>
                        <th scope="col" class="px-4 py-3 text-right font-medium">{{ __('On hand') }}</th>
                        <th scope="col" class="px-4 py-3 text-right font-medium">{{ __('Minimum') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                        <th scope="col" class="px-4 py-3 text-right font-medium">{{ __('Accessible total') }}</th>
                        @if ($this->canConfigureMinimums)
                            <th scope="col" class="px-4 py-3 text-right font-medium sm:px-6">{{ __('Actions') }}</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @forelse ($this->rows as $row)
                        <tr wire:key="inventory-{{ $row->product_id }}-{{ $row->warehouse_id }}" data-test="inventory-row-{{ $row->product_id }}-{{ $row->warehouse_id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/40">
                            <td class="min-w-40 px-4 py-4 sm:px-6">
                                <a href="{{ route('products.show', ['product' => $row->product_id]) }}" wire:navigate class="font-medium hover:underline">{{ $row->product_name }}</a>
                                <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-zinc-500 dark:text-zinc-400">
                                    <span class="font-mono">{{ $row->sku }}</span>
                                    @if (! $row->product_is_active)
                                        <flux:badge size="sm" color="zinc">{{ __('Archived') }}</flux:badge>
                                    @endif
                                </div>
                            </td>
                            <td class="min-w-36 px-4 py-4">
                                <a href="{{ route('warehouses.show', ['warehouseId' => $row->warehouse_id]) }}" wire:navigate class="font-medium hover:underline">{{ $row->warehouse_name }}</a>
                                <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-zinc-500 dark:text-zinc-400">
                                    <span class="font-mono">{{ $row->warehouse_code }}</span>
                                    @if (! $row->warehouse_is_active)
                                        <flux:badge size="sm" color="zinc">{{ __('Inactive') }}</flux:badge>
                                    @endif
                                </div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-4 text-right font-medium tabular-nums">{{ $row->quantity }} <span class="text-xs font-normal text-zinc-500">{{ $row->unit }}</span></td>
                            <td class="whitespace-nowrap px-4 py-4 text-right tabular-nums">
                                @if ($row->minimum_quantity !== null)
                                    {{ $row->minimum_quantity }} <span class="text-xs text-zinc-500">{{ $row->unit }}</span>
                                @else
                                    <span class="text-zinc-500" aria-label="{{ __('Not configured') }}">—</span>
                                @endif
                            </td>
                            <td class="whitespace-nowrap px-4 py-4">
                                @if ($row->is_low_stock)
                                    <flux:badge size="sm" color="amber">{{ __('Low stock') }}</flux:badge>
                                @elseif ($row->minimum_quantity === null)
                                    <flux:badge size="sm" color="zinc">{{ __('No minimum') }}</flux:badge>
                                @else
                                    <flux:badge size="sm" color="green">{{ __('Healthy') }}</flux:badge>
                                @endif
                            </td>
                            <td class="whitespace-nowrap px-4 py-4 text-right font-medium tabular-nums">{{ $row->total_quantity }} <span class="text-xs font-normal text-zinc-500">{{ $row->unit }}</span></td>
                            @if ($this->canConfigureMinimums)
                                <td class="whitespace-nowrap px-4 py-4 text-right sm:px-6">
                                    <flux:button size="sm" variant="ghost" :href="route('inventory.minimums.edit', ['productId' => $row->product_id, 'warehouseId' => $row->warehouse_id])" data-test="edit-minimum-{{ $row->product_id }}-{{ $row->warehouse_id }}" wire:navigate>{{ __('Edit minimum') }}</flux:button>
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $this->canConfigureMinimums ? 7 : 6 }}" class="px-6 py-12 text-center">
                                <flux:heading>{{ __('No inventory found') }}</flux:heading>
                                <flux:subheading>{{ trim($search) !== '' || $warehouseFilter !== '' || $lowStockOnly ? __('No inventory matches your filters.') : __('No balances or minimum quantities have been recorded in your accessible warehouses.') }}</flux:subheading>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($this->rows->hasPages())
            <div class="border-t border-zinc-200 p-4 dark:border-zinc-700">{{ $this->rows->links() }}</div>
        @endif
    </div>
    <flux:text size="sm">{{ __('Accessible totals include all warehouses you can access, regardless of the current warehouse or low-stock filter.') }}</flux:text>
</section>
