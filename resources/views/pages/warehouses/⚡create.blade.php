<?php

use App\Actions\Warehouses\CreateWarehouse;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Create warehouse')] class extends Component {
    public string $code = '';
    public string $name = '';
    public string $address = '';

    public function mount(): void
    {
        Gate::authorize('create', Warehouse::class);
    }

    public function createWarehouse(): void
    {
        Gate::authorize('create', Warehouse::class);

        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        app(CreateWarehouse::class)->handle($actor, $this->code, $this->name, $this->address);

        session()->flash('warehouse_status', __('Warehouse created successfully.'));

        $this->redirectRoute('warehouses.index');
    }
};
?>

<section class="w-full space-y-6">
    <div class="space-y-4">
        <flux:button variant="ghost" icon="arrow-left" size="sm" :href="route('warehouses.index')" wire:navigate>{{ __('Back to warehouses') }}</flux:button>
        <div>
            <flux:heading size="xl" level="1">{{ __('Create warehouse') }}</flux:heading>
            <flux:subheading>{{ __('Register a new warehouse for stock operations.') }}</flux:subheading>
        </div>
    </div>

    <div class="w-full max-w-2xl rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <form wire:submit="createWarehouse" class="space-y-6">
            <div class="flex items-center gap-3">
                <div class="flex size-11 shrink-0 items-center justify-center rounded-lg bg-zinc-100 dark:bg-zinc-800">
                    <flux:icon.building-office-2 class="size-5"/>
                </div>
                <div>
                    <flux:heading size="lg">{{ __('Warehouse information') }}</flux:heading>
                    <flux:subheading>{{ __('Enter the warehouse details.') }}</flux:subheading>
                </div>
            </div>

            <flux:separator/>

            <flux:input wire:model="code" :label="__('Code')" :description="__('A unique identifier that cannot be changed after creation.')" placeholder="WH-001" maxlength="32" required/>
            <flux:input wire:model="name" :label="__('Name')" :placeholder="__('Main Warehouse')" maxlength="255" required/>
            <flux:textarea wire:model="address" :label="__('Address')" :placeholder="__('Street address, city')" rows="3" maxlength="255" required/>

            <div class="flex items-start gap-3 rounded-lg bg-zinc-50 p-4 dark:bg-zinc-800/60">
                <flux:icon.information-circle class="mt-0.5 size-5 shrink-0 text-zinc-500 dark:text-zinc-400"/>
                <p class="text-sm text-zinc-600 dark:text-zinc-400">{{ __('Warehouses are active by default. You can change their operating status from the directory.') }}</p>
            </div>

            <flux:separator/>

            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                <flux:button variant="ghost" :href="route('warehouses.index')" wire:navigate>{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" icon="plus" wire:loading.attr="disabled" wire:target="createWarehouse">{{ __('Create warehouse') }}</flux:button>
            </div>
        </form>
    </div>
</section>
