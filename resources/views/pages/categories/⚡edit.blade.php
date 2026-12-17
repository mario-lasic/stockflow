<?php

use App\Actions\Categories\UpdateCategory;
use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Rename category')] class extends Component {
    #[Locked]
    public int $categoryId;

    public string $name = '';

    public function mount(Category $category): void
    {
        Gate::authorize('update', $category);

        $this->categoryId = $category->id;
        $this->name = $category->name;
    }

    #[Computed]
    public function category(): Category
    {
        $category = Category::query()->findOrFail($this->categoryId);

        Gate::authorize('update', $category);

        return $category;
    }

    public function updateCategory(): void
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        app(UpdateCategory::class)->handle($actor, $this->category, $this->name);

        session()->flash('category_status', __('Category updated successfully.'));
        $this->redirectRoute('categories.index');
    }
};
?>

<section class="w-full space-y-6">
    <flux:button variant="ghost" icon="arrow-left" size="sm" :href="route('categories.index')" wire:navigate>{{ __('Back to categories') }}</flux:button>
    <div><flux:heading size="xl" level="1">{{ __('Rename category') }}</flux:heading><flux:subheading>{{ __('Update the shared classification name.') }}</flux:subheading></div>
    <div class="max-w-xl rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <form wire:submit="updateCategory" class="space-y-6">
            <p class="text-sm text-zinc-500">{{ __('Current name: :name', ['name' => $this->category->name]) }}</p>
            <flux:input wire:model="name" :label="__('Name')" maxlength="100" required/>
            <flux:separator/>
            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                <flux:button variant="ghost" :href="route('categories.index')" wire:navigate>{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="updateCategory">{{ __('Save changes') }}</flux:button>
            </div>
        </form>
    </div>
</section>
