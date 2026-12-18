<?php

use App\Actions\Inventory\SetInventoryMinimum;
use App\Models\InventoryMinimum;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Edit minimum')] class extends Component {
    #[Locked]
    public int $productId;

    #[Locked]
    public int $warehouseId;

    public string $minimum_quantity = '';

    public function mount(int $productId, int $warehouseId): void
    {
        $this->productId = $productId;
        $this->warehouseId = $warehouseId;
        $this->authorizePair();
        $this->minimum_quantity = $this->currentMinimum ?? '';
    }

    public function hydrate(): void
    {
        $this->authorizePair();
    }

    #[Computed]
    public function warehouse(): Warehouse
    {
        Gate::authorize('configureAnyMinimumStock', Warehouse::class);
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $warehouse = Warehouse::query()->visibleTo($actor)->findOrFail($this->warehouseId);
        Gate::authorize('configureMinimumStock', $warehouse);

        return $warehouse;
    }

    #[Computed]
    public function product(): Product
    {
        Gate::authorize('configureAnyMinimumStock', Warehouse::class);
        $product = Product::query()->findOrFail($this->productId);
        Gate::authorize('view', $product);

        return $product;
    }

    #[Computed]
    public function currentMinimum(): ?string
    {
        $this->authorizePair();

        /** @var string|null $minimum */
        $minimum = InventoryMinimum::query()
            ->where('product_id', $this->productId)
            ->where('warehouse_id', $this->warehouseId)
            ->value('minimum_quantity');

        return $minimum;
    }

    public function saveMinimum(): void
    {
        $this->setMinimum($this->minimum_quantity);
        session()->flash('inventory_status', __('Minimum stock updated successfully.'));
        $this->redirectRoute('inventory.index');
    }

    public function removeMinimum(): void
    {
        $this->setMinimum(null);
        session()->flash('inventory_status', __('Minimum stock removed successfully.'));
        $this->redirectRoute('inventory.index');
    }

    private function authorizePair(): void
    {
        Gate::authorize('configureAnyMinimumStock', Warehouse::class);
        Gate::authorize('configureMinimumStock', $this->warehouse);
        Gate::authorize('view', $this->product);
    }

    private function setMinimum(?string $quantity): void
    {
        $this->authorizePair();
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        app(SetInventoryMinimum::class)->handle($actor, $this->product, $this->warehouse, $quantity);
    }
};
?>

<section class="w-full space-y-6">
    <flux:button variant="ghost" icon="arrow-left" size="sm" :href="route('inventory.index')" wire:navigate>{{ __('Back to inventory') }}</flux:button>
    <div>
        <flux:heading size="xl" level="1">{{ __('Edit minimum') }}</flux:heading>
        <flux:subheading>{{ __('Configure a low-stock threshold without changing stock on hand.') }}</flux:subheading>
    </div>

    <div class="max-w-2xl space-y-6 rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <dl class="grid gap-4 rounded-lg bg-zinc-50 p-4 text-sm sm:grid-cols-2 dark:bg-zinc-800/50">
            <div>
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Product') }}</dt>
                <dd class="mt-1 font-medium">{{ $this->product->name }}</dd>
                <dd class="mt-1 font-mono text-xs text-zinc-500">{{ $this->product->sku }}</dd>
                @if (! $this->product->is_active)
                    <flux:badge size="sm" color="zinc" class="mt-2">{{ __('Archived') }}</flux:badge>
                @endif
            </div>
            <div>
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Warehouse') }}</dt>
                <dd class="mt-1 font-medium">{{ $this->warehouse->name }}</dd>
                <dd class="mt-1 font-mono text-xs text-zinc-500">{{ $this->warehouse->code }}</dd>
                @if (! $this->warehouse->is_active)
                    <flux:badge size="sm" color="zinc" class="mt-2">{{ __('Inactive') }}</flux:badge>
                @endif
            </div>
            <div>
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Current minimum') }}</dt>
                <dd class="mt-1 font-medium tabular-nums">{{ $this->currentMinimum === null ? __('Not configured') : $this->currentMinimum.' '.$this->product->unit->value }}</dd>
            </div>
        </dl>

        <form wire:submit="saveMinimum" class="space-y-6">
            <flux:input wire:model="minimum_quantity" :label="__('Minimum quantity')" type="text" inputmode="decimal" :placeholder="__('0.000')" :description="__('Unit: :unit. Enter a non-negative quantity with up to three decimals; pieces must be whole numbers.', ['unit' => $this->product->unit->value])"/>
            <flux:text>{{ __('A minimum of zero never triggers a low-stock alert. Remove the minimum to disable alerts for this pair.') }}</flux:text>
            <flux:separator/>
            <div class="flex flex-wrap justify-between gap-3">
                <div>
                    @if ($this->currentMinimum !== null)
                        <flux:button type="button" variant="ghost" class="!text-red-700 dark:!text-red-400" wire:click="removeMinimum" wire:confirm="{{ __('Remove this minimum stock configuration?') }}" wire:loading.attr="disabled" data-test="remove-minimum">{{ __('Remove minimum') }}</flux:button>
                    @endif
                </div>
                <div class="flex flex-wrap gap-2">
                    <flux:button variant="ghost" :href="route('inventory.index')" wire:navigate>{{ __('Cancel') }}</flux:button>
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" data-test="save-minimum">{{ __('Save minimum') }}</flux:button>
                </div>
            </div>
        </form>
    </div>
</section>
