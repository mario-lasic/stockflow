<?php

use App\Actions\Warehouses\UpdateWarehouse;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Edit warehouse')] class extends Component {
    #[Locked]
    public int $warehouseId;

    public string $name = '';
    public string $address = '';

    public function mount(Warehouse $warehouse): void
    {
        Gate::authorize('update', $warehouse);

        $this->warehouseId = $warehouse->id;
        $this->name = $warehouse->name;
        $this->address = $warehouse->address;
    }

    #[Computed]
    public function warehouse(): Warehouse
    {
        $warehouse = Warehouse::query()->findOrFail($this->warehouseId);

        Gate::authorize('update', $warehouse);

        return $warehouse;
    }

    public function updateWarehouse(): void
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        app(UpdateWarehouse::class)->handle($actor, $this->warehouse, $this->name, $this->address);

        session()->flash('warehouse_status', __('Warehouse updated successfully.'));

        $this->redirectRoute('warehouses.index');
    }
};
?>

<section class="w-full space-y-6">
    <div class="space-y-4">
        <flux:button variant="ghost" icon="arrow-left" size="sm" :href="route('warehouses.index')" wire:navigate>{{ __('Back to warehouses') }}</flux:button>
        <div>
            <flux:heading size="xl" level="1">{{ __('Edit warehouse') }}</flux:heading>
            <flux:subheading>{{ __('Update warehouse information.') }}</flux:subheading>
        </div>
    </div>

    <div class="w-full max-w-2xl rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <form wire:submit="updateWarehouse" class="space-y-6">
            <div class="flex items-center gap-3">
                <div class="flex size-11 shrink-0 items-center justify-center rounded-lg bg-zinc-100 dark:bg-zinc-800">
                    <flux:icon.building-office-2 class="size-5"/>
                </div>
                <div>
                    <flux:heading size="lg">{{ __('Warehouse information') }}</flux:heading>
                    <flux:subheading>{{ __('Update the name and address.') }}</flux:subheading>
                </div>
            </div>

            <flux:separator/>

            <div class="flex flex-wrap items-start justify-between gap-4 rounded-lg border border-zinc-200 bg-zinc-50 p-4 dark:border-zinc-700 dark:bg-zinc-800/50">
                <div class="min-w-0 space-y-1">
                    <p class="text-xs font-medium text-zinc-500 dark:text-zinc-400">{{ __('Code') }}</p>
                    <p class="break-all font-mono text-sm font-medium text-zinc-900 dark:text-zinc-100">{{ $this->warehouse->code }}</p>
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('This identifier cannot be changed.') }}</p>
                </div>
                <flux:badge size="sm" :color="$this->warehouse->is_active ? 'green' : 'zinc'">
                    {{ $this->warehouse->is_active ? __('Active') : __('Inactive') }}
                </flux:badge>
            </div>

            <flux:input wire:model="name" :label="__('Name')" maxlength="255" required/>
            <flux:textarea wire:model="address" :label="__('Address')" rows="3" maxlength="255" required/>

            <flux:separator/>

            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                <flux:button variant="ghost" :href="route('warehouses.index')" wire:navigate>{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="updateWarehouse">{{ __('Save changes') }}</flux:button>
            </div>
        </form>
    </div>
</section>
