<?php

use App\Actions\Products\UpdateProduct;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Edit product')] class extends Component {
    #[Locked]
    public int $productId;

    public string $name = '';
    public string $category_id = '';
    public string $unit = '';
    public string $description = '';

    public function mount(Product $product): void
    {
        Gate::authorize('update', $product);

        $this->productId = $product->id;
        $this->name = $product->name;
        $this->category_id = (string) $product->category_id;
        $this->unit = $product->unit->value;
        $this->description = $product->description ?? '';
    }

    #[Computed]
    public function product(): Product
    {
        $product = Product::query()->findOrFail($this->productId);

        Gate::authorize('update', $product);

        return $product;
    }

    #[Computed]
    public function categories(): Collection
    {
        Gate::authorize('update', $this->product);

        return Category::query()->orderBy('name')->orderBy('id')->get();
    }

    public function updateProduct(): void
    {
        $product = $this->product;
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $validated = $this->validate(['category_id' => ['required', 'integer', 'min:1']]);

        app(UpdateProduct::class)->handle($actor, $product, (int) $validated['category_id'], $this->name, $this->description === '' ? null : $this->description, $this->unit);

        session()->flash('product_status', __('Product updated successfully.'));
        $this->redirectRoute('products.index');
    }
};
?>

<section class="w-full space-y-6">
    <flux:button variant="ghost" icon="arrow-left" size="sm" :href="route('products.index')" wire:navigate>{{ __('Back to products') }}</flux:button>
    <div>
        <flux:heading size="xl" level="1">{{ __('Edit product') }}</flux:heading>
        <flux:subheading>{{ __('Update product information without changing its identity.') }}</flux:subheading>
    </div>
    <div class="max-w-2xl rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <form wire:submit="updateProduct" class="space-y-6">
            <div class="flex flex-wrap items-start justify-between gap-4 rounded-lg border border-zinc-200 bg-zinc-50 p-4 dark:border-zinc-700 dark:bg-zinc-800/50">
                <div class="space-y-1">
                    <p class="text-xs font-medium text-zinc-500">{{ __('SKU') }}</p>
                    <p class="break-all font-mono text-sm font-medium">{{ $this->product->sku }}</p>
                    <p class="text-xs text-zinc-500">{{ __('This identifier cannot be changed.') }}</p>
                </div>
                <flux:badge size="sm" :color="$this->product->is_active ? 'green' : 'zinc'">{{ $this->product->is_active ? __('Active') : __('Archived') }}</flux:badge>
            </div>
            @include('partials.product-form-fields')
            <flux:separator/>
            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                <flux:button variant="ghost" :href="route('products.index')" wire:navigate>{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="updateProduct">{{ __('Save changes') }}</flux:button>
            </div>
        </form>
    </div>
</section>
