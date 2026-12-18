<?php

use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Warehouse details')] class extends Component {
    #[Locked]
    public int $warehouseId;

    public function mount(int $warehouseId): void
    {
        $this->warehouseId = $warehouseId;
        $this->warehouse();
    }

    public function hydrate(): void
    {
        $this->warehouse();
    }

    #[Computed]
    public function warehouse(): Warehouse
    {
        Gate::authorize('viewAny', Warehouse::class);
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return Warehouse::query()->visibleTo($actor)->findOrFail($this->warehouseId);
    }
};
?>

<section class="w-full space-y-6">
    <flux:button variant="ghost" icon="arrow-left" size="sm" :href="route('warehouses.index')" wire:navigate>{{ __('Back to warehouses') }}</flux:button>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ $this->warehouse->name }}</flux:heading>
            <flux:subheading>{{ __('Warehouse details') }}</flux:subheading>
        </div>
        <div class="flex flex-wrap gap-2">
            <flux:button icon="clipboard-document-list" :href="route('inventory.index', ['warehouse' => $this->warehouse->id])" data-test="warehouse-inventory-link" wire:navigate>{{ __('View inventory') }}</flux:button>
            @can('update', $this->warehouse)
                <flux:button variant="primary" :href="route('warehouses.edit', $this->warehouse)" wire:navigate>{{ __('Edit warehouse') }}</flux:button>
            @endcan
        </div>
    </div>
    <div class="max-w-2xl space-y-5 rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:heading size="lg">{{ __('Warehouse information') }}</flux:heading>
            <flux:badge :color="$this->warehouse->is_active ? 'green' : 'zinc'">{{ $this->warehouse->is_active ? __('Active') : __('Inactive') }}</flux:badge>
        </div>
        <flux:separator/>
        <dl class="space-y-4 text-sm">
            <div><dt class="text-zinc-500 dark:text-zinc-400">{{ __('Code') }}</dt><dd class="break-all font-mono font-medium">{{ $this->warehouse->code }}</dd></div>
            <div><dt class="text-zinc-500 dark:text-zinc-400">{{ __('Name') }}</dt><dd class="break-words font-medium">{{ $this->warehouse->name }}</dd></div>
            <div><dt class="text-zinc-500 dark:text-zinc-400">{{ __('Address') }}</dt><dd class="break-words">{{ $this->warehouse->address }}</dd></div>
        </dl>
    </div>
</section>
