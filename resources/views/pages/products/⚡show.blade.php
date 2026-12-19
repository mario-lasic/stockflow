<?php

use App\Actions\Products\ArchiveProduct;
use App\Actions\Products\ReactivateProduct;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Product details')] class extends Component {
    #[Locked]
    public int $productId;

    public function mount(Product $product): void
    {
        Gate::authorize('view', $product);

        $this->productId = $product->id;
    }

    #[Computed]
    public function product(): Product
    {
        $product = Product::query()->with('category')->findOrFail($this->productId);

        Gate::authorize('view', $product);

        return $product;
    }

    public function archiveProduct(): void
    {
        $product = $this->product;
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $this->resetErrorBag();

        app(ArchiveProduct::class)->handle($actor, $product);

        session()->flash('product_status', __('Product archived successfully.'));
        $this->redirectRoute('products.show', ['product' => $product->id]);
    }

    public function reactivateProduct(): void
    {
        $product = $this->product;
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        app(ReactivateProduct::class)->handle($actor, $product);

        session()->flash('product_status', __('Product reactivated successfully.'));
        $this->redirectRoute('products.show', ['product' => $product->id]);
    }
};
?>

<section class="w-full space-y-6">
    <flux:button variant="ghost" icon="arrow-left" size="sm" :href="route('products.index')" wire:navigate>{{ __('Back to products') }}</flux:button>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0 space-y-1">
            <flux:heading size="xl" level="1" class="break-words">{{ $this->product->name }}</flux:heading>
            <flux:subheading>{{ __('Shared catalog record') }}</flux:subheading>
        </div>
        <div class="flex flex-wrap gap-2">
            @can('update', $this->product)
                <flux:button :href="route('products.edit', $this->product)" wire:navigate>{{ __('Edit product') }}</flux:button>
            @endcan
            @if ($this->product->is_active)
                @can('archive', $this->product)
                    <flux:button variant="danger" wire:click="archiveProduct" wire:confirm="{{ __('Archive this product?') }}" wire:loading.attr="disabled" wire:target="archiveProduct" data-test="archive-product">{{ __('Archive product') }}</flux:button>
                @endcan
            @else
                @can('reactivate', $this->product)
                    <flux:button variant="primary" wire:click="reactivateProduct" wire:confirm="{{ __('Reactivate this product?') }}" wire:loading.attr="disabled" wire:target="reactivateProduct" data-test="reactivate-product">{{ __('Reactivate product') }}</flux:button>
                @endcan
            @endif
        </div>
    </div>
    @if (session('product_status'))
        <div role="status" class="rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-800 dark:bg-green-950/30 dark:text-green-300">
            {{ session('product_status') }}
        </div>
    @endif
    @error('product')
        <div role="alert" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-800 dark:bg-red-950/30 dark:text-red-300">{{ $message }}</div>
    @enderror

    <div class="max-w-3xl space-y-6 rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <dl class="grid gap-6 sm:grid-cols-2">
            <div><dt class="text-sm text-zinc-500">{{ __('SKU') }}</dt><dd class="break-all font-mono">{{ $this->product->sku }}</dd></div>
            <div><dt class="text-sm text-zinc-500">{{ __('Category') }}</dt><dd class="break-words">{{ $this->product->category->name }}</dd></div>
            <div><dt class="text-sm text-zinc-500">{{ __('Base unit') }}</dt><dd>{{ $this->product->unit->value }}</dd></div>
            <div><dt class="text-sm text-zinc-500">{{ __('Status') }}</dt><dd><flux:badge size="sm" :color="$this->product->is_active ? 'green' : 'zinc'">{{ $this->product->is_active ? __('Active') : __('Archived') }}</flux:badge></dd></div>
        </dl>
        <flux:separator/>
        <div class="space-y-2">
            <flux:heading>{{ __('Description') }}</flux:heading>
            <p class="whitespace-pre-wrap break-words text-sm text-zinc-600 dark:text-zinc-300">{{ $this->product->description ?? __('No description provided.') }}</p>
        </div>
    </div>
</section>
