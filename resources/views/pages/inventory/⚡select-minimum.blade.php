<?php

use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Configure minimum')] class extends Component {
    public string $productSearch = '';
    public string $warehouseSearch = '';
    public string $productId = '';
    public string $warehouseId = '';

    public function mount(): void
    {
        Gate::authorize('configureAnyMinimumStock', Warehouse::class);
    }

    public function hydrate(): void
    {
        Gate::authorize('configureAnyMinimumStock', Warehouse::class);
    }

    #[Computed]
    public function products(): Collection
    {
        Gate::authorize('configureAnyMinimumStock', Warehouse::class);
        Gate::authorize('viewAny', Product::class);

        $query = Product::query();
        $term = trim($this->productSearch);

        if (str_contains($this->productSearch, "\0")) {
            $query->whereRaw('1 = 0');
        } elseif ($term !== '') {
            $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(sku ILIKE ? ESCAPE '!' OR name ILIKE ? ESCAPE '!')", [$pattern, $pattern]);
        }

        return $query->orderBy('sku')->limit(50)->get();
    }

    #[Computed]
    public function warehouses(): Collection
    {
        Gate::authorize('configureAnyMinimumStock', Warehouse::class);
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

        return $query->orderBy('code')->limit(50)->get();
    }

    public function updatedProductSearch(): void
    {
        $this->reset('productId');
        $this->resetValidation('productId');
    }

    public function updatedWarehouseSearch(): void
    {
        $this->reset('warehouseId');
        $this->resetValidation('warehouseId');
    }

    public function selectPair(): void
    {
        Gate::authorize('configureAnyMinimumStock', Warehouse::class);
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $this->validate([
            'productId' => ['required', 'integer', 'min:1'],
            'warehouseId' => ['required', 'integer', 'min:1'],
        ], [], ['productId' => 'product', 'warehouseId' => 'warehouse']);

        $warehouse = Warehouse::query()->visibleTo($actor)->findOrFail((int) $this->warehouseId);
        Gate::authorize('configureMinimumStock', $warehouse);
        $product = Product::query()->findOrFail((int) $this->productId);
        Gate::authorize('view', $product);

        $this->redirectRoute('inventory.minimums.edit', [
            'productId' => $product->id,
            'warehouseId' => $warehouse->id,
        ]);
    }
};
?>

<section class="w-full space-y-6">
    <flux:button variant="ghost" icon="arrow-left" size="sm" :href="route('inventory.index')" wire:navigate>{{ __('Back to inventory') }}</flux:button>
    <div>
        <flux:heading size="xl" level="1">{{ __('Configure minimum') }}</flux:heading>
        <flux:subheading>{{ __('Choose a product and warehouse, including pairs without any current stock.') }}</flux:subheading>
    </div>

    <div class="max-w-2xl rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <form wire:submit="selectPair" class="space-y-6">
            <div class="space-y-3">
                <flux:heading size="lg">{{ __('Product') }}</flux:heading>
                <flux:input wire:model.live.debounce.300ms="productSearch" icon="magnifying-glass" :placeholder="__('Search SKU or name')" :aria-label="__('Search products')"/>
                <flux:select wire:model.live="productId" :label="__('Select product')">
                    <flux:select.option value="">{{ __('Choose a product') }}</flux:select.option>
                    @foreach ($this->products as $product)
                        <flux:select.option :value="(string) $product->id">{{ $product->sku }} — {{ $product->name }}{{ $product->is_active ? '' : ' (Archived)' }}</flux:select.option>
                    @endforeach
                </flux:select>
                @if ($this->products->count() === 50)
                    <flux:text size="sm">{{ __('Search to narrow the results.') }}</flux:text>
                @elseif ($this->products->isEmpty())
                    <flux:text size="sm">{{ __('No products found.') }}</flux:text>
                @endif
            </div>
            <flux:separator/>
            <div class="space-y-3">
                <flux:heading size="lg">{{ __('Warehouse') }}</flux:heading>
                <flux:input wire:model.live.debounce.300ms="warehouseSearch" icon="magnifying-glass" :placeholder="__('Search code or name')" :aria-label="__('Search warehouses')"/>
                <flux:select wire:model.live="warehouseId" :label="__('Select warehouse')">
                    <flux:select.option value="">{{ __('Choose a warehouse') }}</flux:select.option>
                    @foreach ($this->warehouses as $warehouse)
                        <flux:select.option :value="(string) $warehouse->id">{{ $warehouse->code }} — {{ $warehouse->name }}{{ $warehouse->is_active ? '' : ' (Inactive)' }}</flux:select.option>
                    @endforeach
                </flux:select>
                @if ($this->warehouses->count() === 50)
                    <flux:text size="sm">{{ __('Search to narrow the results.') }}</flux:text>
                @elseif ($this->warehouses->isEmpty())
                    <flux:text size="sm">{{ __('No warehouses found.') }}</flux:text>
                @endif
            </div>
            <flux:separator/>
            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                <flux:button variant="ghost" :href="route('inventory.index')" wire:navigate>{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="selectPair">{{ __('Continue') }}</flux:button>
            </div>
        </form>
    </div>
</section>
