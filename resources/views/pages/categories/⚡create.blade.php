<?php

use App\Actions\Categories\CreateCategory;
use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Create category')] class extends Component {
    public string $name = '';

    public function mount(): void
    {
        Gate::authorize('create', Category::class);
    }

    public function hydrate(): void
    {
        Gate::authorize('create', Category::class);
    }

    public function createCategory(): void
    {
        Gate::authorize('create', Category::class);
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        app(CreateCategory::class)->handle($actor, $this->name);

        session()->flash('category_status', __('Category created successfully.'));
        $this->redirectRoute('categories.index');
    }
};
?>

<section class="w-full space-y-6">
    <flux:button variant="ghost" icon="arrow-left" size="sm" :href="route('categories.index')" wire:navigate>{{ __('Back to categories') }}</flux:button>
    <div><flux:heading size="xl" level="1">{{ __('Create category') }}</flux:heading><flux:subheading>{{ __('Add a classification to the shared catalog.') }}</flux:subheading></div>
    <div class="max-w-xl rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <form wire:submit="createCategory" class="space-y-6">
            <flux:input wire:model="name" :label="__('Name')" maxlength="100" placeholder="Components" required/>
            <flux:separator/>
            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                <flux:button variant="ghost" :href="route('categories.index')" wire:navigate>{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="createCategory">{{ __('Create category') }}</flux:button>
            </div>
        </form>
    </div>
</section>
