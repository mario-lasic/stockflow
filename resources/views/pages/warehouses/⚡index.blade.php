<?php

use App\Actions\Warehouses\DeactivateWarehouse;
use App\Actions\Warehouses\ReactivateWarehouse;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Warehouses')] class extends Component {
    use WithPagination;

    public function mount(): void
    {
        Gate::authorize('viewAny', Warehouse::class);
    }

    #[Computed]
    public function warehouses(): LengthAwarePaginator
    {
        Gate::authorize('viewAny', Warehouse::class);

        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return Warehouse::query()
            ->visibleTo($actor)
            ->orderBy('code')
            ->paginate(perPage: 15);
    }

    public function selectWarehouse(int $id): void
    {
        Gate::authorize('viewAny', Warehouse::class);
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $warehouse = Warehouse::query()->visibleTo($actor)->findOrFail($id);

        $this->redirectRoute('warehouses.show', ['warehouseId' => $warehouse->id]);
    }

    public function deactivateWarehouse(int $id): void
    {
        $this->changeStatus($id, false);
    }

    public function reactivateWarehouse(int $id): void
    {
        $this->changeStatus($id, true);
    }

    private function changeStatus(int $id, bool $activate): void
    {
        Gate::authorize('manage', Warehouse::class);

        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $warehouse = Warehouse::query()->visibleTo($actor)->findOrFail($id);

        $this->resetErrorBag();

        if ($activate) {
            app(ReactivateWarehouse::class)->handle($actor, $warehouse);
        } else {
            app(DeactivateWarehouse::class)->handle($actor, $warehouse);
        }

        unset($this->warehouses);

        session()->flash('warehouse_status', $activate
            ? __('Warehouse reactivated successfully.')
            : __('Warehouse deactivated successfully.'));
    }
};
?>

<section class="w-full space-y-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Warehouses') }}</flux:heading>
            <flux:subheading>{{ __('View warehouses available to your account.') }}</flux:subheading>
        </div>

        @can('create', \App\Models\Warehouse::class)
            <flux:button variant="primary" icon="plus" :href="route('warehouses.create')" wire:navigate>
                {{ __('Create warehouse') }}
            </flux:button>
        @endcan
    </div>

    @if (session('warehouse_status'))
        <div role="status" class="flex items-center gap-3 rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-800 dark:bg-green-950/30 dark:text-green-300">
            <flux:icon.check-circle class="size-5 shrink-0"/>
            {{ session('warehouse_status') }}
        </div>
    @endif

    @error('warehouse')
        <div role="alert" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-800 dark:bg-red-950/30 dark:text-red-300">{{ $message }}</div>
    @enderror

    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <div class="border-b border-zinc-200 p-4 sm:p-6 dark:border-zinc-700">
            <flux:heading size="lg">{{ __('Warehouse directory') }}</flux:heading>
            <flux:subheading>
                {{ trans_choice(':count warehouse|:count warehouses', $this->warehouses->total(), ['count' => $this->warehouses->total()]) }}
            </flux:subheading>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-zinc-200 bg-zinc-50 text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-zinc-400">
                    <tr>
                        <th scope="col" class="px-4 py-3 font-medium sm:px-6">{{ __('Code') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Name') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Address') }}</th>
                        <th scope="col" class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                        <th scope="col" class="px-4 py-3 text-right font-medium sm:px-6">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @forelse ($this->warehouses as $warehouse)
                        <tr wire:key="warehouse-{{ $warehouse->id }}" data-test="warehouse-{{ $warehouse->id }}" class="transition-colors hover:bg-zinc-50 dark:hover:bg-zinc-800/40">
                            <td class="px-4 py-4 sm:px-6">
                                <span class="whitespace-nowrap rounded-md bg-zinc-100 px-2 py-1 font-mono text-xs font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">{{ $warehouse->code }}</span>
                            </td>
                            <td class="min-w-40 break-words px-4 py-4 font-medium text-zinc-900 dark:text-zinc-100">{{ $warehouse->name }}</td>
                            <td class="min-w-48 break-words px-4 py-4 text-zinc-600 dark:text-zinc-400">{{ $warehouse->address }}</td>
                            <td class="whitespace-nowrap px-4 py-4">
                                <span data-test="warehouse-status">
                                    <flux:badge size="sm" :color="$warehouse->is_active ? 'green' : 'zinc'">
                                        {{ $warehouse->is_active ? __('Active') : __('Inactive') }}
                                    </flux:badge>
                                </span>
                            </td>
                            <td class="px-4 py-4 sm:px-6">
                                <div class="flex items-center justify-end gap-2 whitespace-nowrap">
                                    <flux:button size="sm" variant="ghost" data-test="view-warehouse-{{ $warehouse->id }}" wire:click="selectWarehouse({{ $warehouse->id }})">{{ __('View') }}</flux:button>
                                    @can('update', $warehouse)
                                        <flux:button size="sm" variant="ghost" :href="route('warehouses.edit', $warehouse)" wire:navigate>{{ __('Edit') }}</flux:button>
                                    @endcan
                                    @if ($warehouse->is_active)
                                        @can('deactivate', $warehouse)
                                            <flux:button size="sm" variant="ghost" class="!text-red-700 dark:!text-red-400" wire:click="deactivateWarehouse({{ $warehouse->id }})" wire:confirm="{{ __('Deactivate warehouse :code?', ['code' => $warehouse->code]) }}" wire:loading.attr="disabled">{{ __('Deactivate') }}</flux:button>
                                        @endcan
                                    @else
                                        @can('reactivate', $warehouse)
                                            <flux:button size="sm" variant="ghost" wire:click="reactivateWarehouse({{ $warehouse->id }})" wire:confirm="{{ __('Reactivate warehouse :code?', ['code' => $warehouse->code]) }}" wire:loading.attr="disabled">{{ __('Reactivate') }}</flux:button>
                                        @endcan
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-6 py-12 text-center">
                                <flux:icon.building-office-2 class="mx-auto mb-3 size-8 text-zinc-400"/>
                                <flux:heading>{{ __('No warehouses found') }}</flux:heading>
                                @can('create', \App\Models\Warehouse::class)
                                    <flux:subheading>{{ __('Create a warehouse to get started.') }}</flux:subheading>
                                @else
                                    <flux:subheading>{{ __('No warehouses are assigned to your account.') }}</flux:subheading>
                                @endcan
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($this->warehouses->hasPages())
            <div class="border-t border-zinc-200 p-4 sm:px-6 dark:border-zinc-700">
                {{ $this->warehouses->links() }}
            </div>
        @endif
    </div>
</section>
