<?php

use App\Actions\Suppliers\CreateSupplier;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Create supplier')] class extends Component {
    public string $name = '';
    public string $contact_name = '';
    public string $email = '';
    public string $phone = '';
    public string $address = '';

    public function mount(): void
    {
        Gate::authorize('create', Supplier::class);
    }

    public function hydrate(): void
    {
        Gate::authorize('create', Supplier::class);
    }

    public function createSupplier(): void
    {
        Gate::authorize('create', Supplier::class);
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        app(CreateSupplier::class)->handle(
            $actor,
            $this->name,
            $this->contact_name === '' ? null : $this->contact_name,
            $this->email === '' ? null : $this->email,
            $this->phone === '' ? null : $this->phone,
            $this->address === '' ? null : $this->address,
        );

        session()->flash('supplier_status', __('Supplier created successfully.'));
        $this->redirectRoute('suppliers.index');
    }
};
?>

<section class="w-full space-y-6">
    <flux:button variant="ghost" icon="arrow-left" size="sm" :href="route('suppliers.index')" wire:navigate>{{ __('Back to suppliers') }}</flux:button>
    <flux:heading size="xl" level="1">{{ __('Create supplier') }}</flux:heading>
    <div class="max-w-2xl rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <form wire:submit="createSupplier" class="space-y-6">
            @include('partials.supplier-form-fields')
            <flux:separator/>
            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                <flux:button variant="ghost" :href="route('suppliers.index')" wire:navigate>{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="createSupplier">{{ __('Create supplier') }}</flux:button>
            </div>
        </form>
    </div>
</section>
