<?php

use App\Actions\Suppliers\ArchiveSupplier;
use App\Actions\Suppliers\ReactivateSupplier;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Supplier details')] class extends Component {
    #[Locked]
    public int $supplierId;

    public function mount(Supplier $supplier): void
    {
        Gate::authorize('view', $supplier);

        $this->supplierId = $supplier->id;
    }

    #[Computed]
    public function supplier(): Supplier
    {
        $supplier = Supplier::query()->findOrFail($this->supplierId);

        Gate::authorize('view', $supplier);

        return $supplier;
    }

    public function archiveSupplier(): void
    {
        $supplier = $this->supplier;
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        app(ArchiveSupplier::class)->handle($actor, $supplier);

        session()->flash('supplier_status', __('Supplier archived successfully.'));
        $this->redirectRoute('suppliers.show', ['supplier' => $supplier->id]);
    }

    public function reactivateSupplier(): void
    {
        $supplier = $this->supplier;
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        app(ReactivateSupplier::class)->handle($actor, $supplier);

        session()->flash('supplier_status', __('Supplier reactivated successfully.'));
        $this->redirectRoute('suppliers.show', ['supplier' => $supplier->id]);
    }
};
?>

<section class="w-full space-y-6">
    <flux:button variant="ghost" icon="arrow-left" size="sm" :href="route('suppliers.index')" wire:navigate>{{ __('Back to suppliers') }}</flux:button>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0 space-y-1">
            <flux:heading size="xl" level="1" class="break-words">{{ $this->supplier->name }}</flux:heading>
        </div>
        <div class="flex flex-wrap gap-2">
            @can('update', $this->supplier)
                <flux:button :href="route('suppliers.edit', $this->supplier)" wire:navigate>{{ __('Edit supplier') }}</flux:button>
            @endcan
            @if ($this->supplier->is_active)
                @can('archive', $this->supplier)
                    <flux:button variant="danger" wire:click="archiveSupplier" wire:confirm="{{ __('Archive this supplier?') }}" wire:loading.attr="disabled" wire:target="archiveSupplier" data-test="archive-supplier">{{ __('Archive supplier') }}</flux:button>
                @endcan
            @else
                @can('reactivate', $this->supplier)
                    <flux:button variant="primary" wire:click="reactivateSupplier" wire:confirm="{{ __('Reactivate this supplier?') }}" wire:loading.attr="disabled" wire:target="reactivateSupplier" data-test="reactivate-supplier">{{ __('Reactivate supplier') }}</flux:button>
                @endcan
            @endif
        </div>
    </div>
    @if (session('supplier_status'))
        <div role="status" class="rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-800 dark:bg-green-950/30 dark:text-green-300">
            {{ session('supplier_status') }}
        </div>
    @endif
    <div class="max-w-3xl space-y-6 rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <dl class="grid gap-6 sm:grid-cols-2">
            <div><dt class="text-sm text-zinc-500">{{ __('Contact name') }}</dt><dd class="break-words">{{ $this->supplier->contact_name ?? '—' }}</dd></div>
            <div><dt class="text-sm text-zinc-500">{{ __('Email') }}</dt><dd class="break-all">{{ $this->supplier->email ?? '—' }}</dd></div>
            <div><dt class="text-sm text-zinc-500">{{ __('Phone') }}</dt><dd>{{ $this->supplier->phone ?? '—' }}</dd></div>
            <div><dt class="text-sm text-zinc-500">{{ __('Status') }}</dt><dd><flux:badge size="sm" :color="$this->supplier->is_active ? 'green' : 'zinc'">{{ $this->supplier->is_active ? __('Active') : __('Archived') }}</flux:badge></dd></div>
        </dl>
        <flux:separator/>
        <div class="space-y-2">
            <flux:heading>{{ __('Address') }}</flux:heading>
            <p class="whitespace-pre-wrap break-words text-sm text-zinc-600 dark:text-zinc-300">{{ $this->supplier->address ?? __('No address provided.') }}</p>
        </div>
    </div>
</section>
