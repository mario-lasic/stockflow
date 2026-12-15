<?php

use App\Actions\Products\CreateProduct;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Create product')] class extends Component {
    public string $sku = '';
    public string $name = '';
    public string $category_id = '';
    public string $unit = '';
    public string $description = '';

    public function mount(): void
    {
        Gate::authorize('create', Product::class);
    }

    #[Computed]
    public function categories(): Collection
    {
        Gate::authorize('create', Product::class);

        return Category::query()->orderBy('name')->orderBy('id')->get();
    }

    public function createProduct(): void
    {
        Gate::authorize('create', Product::class);
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $validated = $this->validate(['category_id' => ['required', 'integer', 'min:1']]);

        app(CreateProduct::class)->handle($actor, (int) $validated['category_id'], $this->sku, $this->name, $this->description === '' ? null : $this->description, $this->unit);

        session()->flash('product_status', __('Product created successfully.'));
        $this->redirectRoute('products.index');
    }
};
?>

<section class="w-full space-y-6">
    <flux:button variant="ghost" icon="arrow-left" size="sm" :href="route('products.index')" wire:navigate>{{ __('Back to products') }}</flux:button>
    <div>
        <flux:heading size="xl" level="1">{{ __('Create product') }}</flux:heading>
        <flux:subheading>{{ __('Register a shared product identity.') }}</flux:subheading>
    </div>
    <div class="max-w-2xl rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
        @if ($this->categories->isEmpty())
            <div role="status" class="space-y-3 rounded-lg bg-zinc-100 p-4 text-sm dark:bg-zinc-800">
                <p>{{ __('A category must exist before a product can be created.') }}</p>
                @can('create', \App\Models\Category::class)
                    <flux:button size="sm" :href="route('categories.create')" wire:navigate>{{ __('Create category') }}</flux:button>
                @else
                    <p>{{ __('Ask an administrator to create a category.') }}</p>
                @endcan
            </div>
        @endif
        <form wire:submit="createProduct" class="mt-4 space-y-6">
            <flux:input wire:model="sku" :label="__('SKU')" :description="__('Unique identifier. It cannot be changed after creation.')" placeholder="PRD-001" maxlength="64" required/>
            @include('partials.product-form-fields')
            <flux:separator/>
            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                <flux:button variant="ghost" :href="route('products.index')" wire:navigate>{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" :disabled="$this->categories->isEmpty()" wire:loading.attr="disabled" wire:target="createProduct">{{ __('Create product') }}</flux:button>
            </div>
        </form>
    </div>
</section>
