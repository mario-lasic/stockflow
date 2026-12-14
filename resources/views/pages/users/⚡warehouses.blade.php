<?php

use App\Actions\Warehouses\AssignWarehouse;
use App\Actions\Warehouses\RemoveWarehouseAssignment;
use App\Enums\UserRole;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Warehouse assignments')] class extends Component {
    use WithPagination;

    #[Locked]
    public int $userId;

    public function mount(int $userId): void
    {
        $this->userId = $userId;
        $this->target();
    }

    public function hydrate(): void
    {
        $this->target();
    }

    #[Computed]
    public function target(): User
    {
        Gate::authorize('manage', Warehouse::class);
        $target = User::query()->findOrFail($this->userId);
        Gate::authorize('assignWarehouses', $target);

        return $target;
    }

    #[Computed]
    public function warehouses(): LengthAwarePaginator
    {
        $target = $this->target;
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return Warehouse::query()->visibleTo($actor)
            ->withExists(['users as assigned_to_target' => fn ($query) => $query->whereKey($target->id)])
            ->orderBy('code')
            ->paginate(perPage: 15);
    }

    public function assignWarehouse(int $id): void
    {
        $this->changeAssignment($id, true);
    }

    public function removeWarehouseAssignment(int $id): void
    {
        $this->changeAssignment($id, false);
    }

    private function changeAssignment(int $id, bool $assign): void
    {
        $target = $this->target;
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);
        $warehouse = Warehouse::query()->visibleTo($actor)->findOrFail($id);

        if ($assign) {
            app(AssignWarehouse::class)->handle($actor, $target, $warehouse);
        } else {
            app(RemoveWarehouseAssignment::class)->handle($actor, $target, $warehouse);
        }

        unset($this->warehouses);
        session()->flash('assignment_status', $assign ? __('Warehouse assigned.') : __('Warehouse assignment removed.'));
    }
};
?>

<section class="w-full space-y-6">
    <flux:button variant="ghost" icon="arrow-left" size="sm" :href="route('users.index')" wire:navigate>{{ __('Back to users') }}</flux:button>
    <div>
        <flux:heading size="xl" level="1">{{ __('Warehouse assignments') }}</flux:heading>
        <flux:subheading>{{ __('Manage warehouse access for :name.', ['name' => $this->target->name]) }}</flux:subheading>
    </div>
    <div class="rounded-xl border border-zinc-200 bg-zinc-50 p-4 text-sm dark:border-zinc-700 dark:bg-zinc-900">
        <p class="font-medium">{{ $this->target->name }} · {{ __(Str::headline($this->target->role->value)) }}</p>
        <p class="break-all text-zinc-500 dark:text-zinc-400">{{ $this->target->email }}</p>
        @if ($this->target->role === UserRole::Admin)
            <p class="mt-2">{{ __('Administrators have global access. Stored assignments apply if the account later has an operational role.') }}</p>
        @endif
        @if (! $this->target->is_active || ! $this->target->hasVerifiedEmail())
            <p class="mt-2">{{ __('This account cannot access warehouses until it is active and verified.') }}</p>
        @endif
    </div>
    @if (session('assignment_status'))
        <p role="status" class="rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-800 dark:bg-green-950/30 dark:text-green-300">{{ session('assignment_status') }}</p>
    @endif
    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <div class="border-b border-zinc-200 p-4 sm:p-6 dark:border-zinc-700">
            <flux:heading size="lg">{{ __('Available warehouses') }}</flux:heading>
            <flux:subheading>{{ __('Grant or remove individual assignments.') }}</flux:subheading>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-zinc-200 bg-zinc-50 text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-zinc-400">
                    <tr><th scope="col" class="px-4 py-3">{{ __('Warehouse') }}</th><th scope="col" class="px-4 py-3">{{ __('Status') }}</th><th scope="col" class="px-4 py-3">{{ __('Assignment') }}</th><th scope="col" class="px-4 py-3 text-right">{{ __('Actions') }}</th></tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @forelse ($this->warehouses as $warehouse)
                        <tr wire:key="assignment-{{ $warehouse->id }}" data-test="assignment-{{ $warehouse->id }}">
                            <td class="px-4 py-4"><p class="font-medium">{{ $warehouse->name }}</p><p class="font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $warehouse->code }}</p></td>
                            <td class="px-4 py-4"><flux:badge size="sm" :color="$warehouse->is_active ? 'green' : 'zinc'">{{ $warehouse->is_active ? __('Active') : __('Inactive') }}</flux:badge></td>
                            <td class="px-4 py-4"><flux:badge size="sm" :color="$warehouse->assigned_to_target ? 'green' : 'zinc'">{{ $warehouse->assigned_to_target ? __('Assigned') : __('Not assigned') }}</flux:badge></td>
                            <td class="px-4 py-4 text-right">
                                @if ($warehouse->assigned_to_target)
                                    <flux:button size="sm" variant="ghost" class="!text-red-700 dark:!text-red-400" wire:click="removeWarehouseAssignment({{ $warehouse->id }})" wire:confirm="{{ __('Remove access to :code?', ['code' => $warehouse->code]) }}" wire:loading.attr="disabled">{{ __('Remove') }}</flux:button>
                                @else
                                    <flux:button size="sm" variant="ghost" wire:click="assignWarehouse({{ $warehouse->id }})" wire:loading.attr="disabled">{{ __('Assign') }}</flux:button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">{{ __('No warehouses found') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($this->warehouses->hasPages())
            <div class="border-t border-zinc-200 p-4 dark:border-zinc-700">{{ $this->warehouses->links() }}</div>
        @endif
    </div>
</section>
