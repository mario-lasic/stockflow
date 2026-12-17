<?php

use App\Actions\Suppliers\UpdateSupplier;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Edit supplier')] class extends Component {
    #[Locked]
    public int $supplierId;

    public string $name = '';
    public string $contact_name = '';
    public string $email = '';
    public string $phone = '';
    public string $address = '';

    public function mount(Supplier $supplier): void
    {
        Gate::authorize('update', $supplier);

        $this->supplierId = $supplier->id;
        $this->name = $supplier->name;
        $this->contact_name = $supplier->contact_name ?? '';
        $this->email = $supplier->email ?? '';
        $this->phone = $supplier->phone ?? '';
        $this->address = $supplier->address ?? '';
    }

    #[Computed]
    public function supplier(): Supplier
    {
        $supplier = Supplier::query()->findOrFail($this->supplierId);

        Gate::authorize('update', $supplier);

        return $supplier;
    }

    public function updateSupplier(): void
    {
        $supplier = $this->supplier;
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        app(UpdateSupplier::class)->handle(
            $actor,
            $supplier,
            $this->name,
            $this->contact_name === '' ? null : $this->contact_name,
            $this->email === '' ? null : $this->email,
            $this->phone === '' ? null : $this->phone,
            $this->address === '' ? null : $this->address,
        );

        session()->flash('supplier_status', __('Supplier updated successfully.'));
        $this->redirectRoute('suppliers.index');
    }
};
?>

<section class="w-full space-y-6">
    <flux:button variant="ghost" icon="arrow-left" size="sm" :href="route('suppliers.index')" wire:navigate>{{ __('Back to suppliers') }}</flux:button>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="xl" level="1">{{ __('Edit supplier') }}</flux:heading>
        <flux:badge size="sm" :color="$this->supplier->is_active ? 'green' : 'zinc'">{{ $this->supplier->is_active ? __('Active') : __('Archived') }}</flux:badge>
    </div>
    <div class="max-w-2xl rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <form wire:submit="updateSupplier" class="space-y-6">
            @include('partials.supplier-form-fields')
            <flux:separator/>
            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                <flux:button variant="ghost" :href="route('suppliers.index')" wire:navigate>{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="updateSupplier">{{ __('Save changes') }}</flux:button>
            </div>
        </form>
    </div>
</section>
