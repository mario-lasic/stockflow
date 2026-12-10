<?php

use App\Actions\Users\CreateUser;
use App\Actions\Users\SendPasswordSetupLink;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Component;
use Illuminate\Support\Facades\Password;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

new #[Title('Create user')] class extends Component {
    public string $name = '';
    public string $email = '';
    public string $role = '';

    public function mount(): void
    {
        Gate::authorize('create', User::class);
    }

    public function createUser(): void
    {
        Gate::authorize('create', User::class);
        $actor = Auth::user();
        $createUserAction = app(CreateUser::class);
        $sendPasswordAction = app(SendPasswordSetupLink::class);

        $role = UserRole::tryFrom($this->role);
        if ($role === null) {
            throw ValidationException::withMessages([
                'role' => 'The selected role is invalid.',
            ]);
        }

        $user = $createUserAction->handle($actor, $this->name, $this->email, $role);

        try {
            $setupStatus = $sendPasswordAction->handle($actor, $user);
            if ($setupStatus === Password::ResetLinkSent) {
                session()->flash('user_creation_status', 'setup_sent');
            } else {
                session()->flash('user_creation_status', 'setup_failed');
            }
        } catch (TransportExceptionInterface) {
            session()->flash('user_creation_status', 'setup_failed');
        }

        $this->redirectRoute('users.index');
    }
};
?>


<section class="w-full space-y-6">
    {{-- Page header --}}
    <div class="space-y-4">
        <flux:button
            variant="ghost"
            icon="arrow-left"
            size="sm"
            :href="route('users.index')"
            wire:navigate
        >
            {{ __('Back to users') }}
        </flux:button>

        <div>
            <flux:heading size="xl" level="1">
                {{ __('Create user') }}
            </flux:heading>

            <flux:subheading>
                {{ __('Create a new user account and assign a role.') }}
            </flux:subheading>
        </div>
    </div>

    {{-- Account creation card --}}
    <div
        class="w-full max-w-2xl rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <form wire:submit="createUser" class="space-y-6">

            {{-- Card header --}}
            <div class="flex items-center gap-3">
                <div class="flex size-11 shrink-0 items-center justify-center rounded-lg bg-zinc-100 dark:bg-zinc-800">
                    <flux:icon.user-plus class="size-5"/>
                </div>

                <div>
                    <flux:heading size="lg">
                        {{ __('Account information') }}
                    </flux:heading>

                    <flux:subheading>
                        {{ __("Enter the new user's details.") }}
                    </flux:subheading>
                </div>
            </div>

            <flux:separator/>

            {{-- Name --}}
            <flux:input
                wire:model="name"
                :label="__('Name')"
                :placeholder="__('Full name')"
                type="text"
                required
            />

            {{-- Email --}}
            <flux:input
                wire:model="email"
                :label="__('Email address')"
                placeholder="name@example.com"
                type="email"
                required
            />

            {{-- Role --}}
            <flux:select
                wire:model="role"
                :label="__('Role')"
                :description="__('Determines the user\'s permissions within StockFlow.')"
                required
            >
                <flux:select.option value="">
                    {{ __('Select a role') }}
                </flux:select.option>

                @foreach (UserRole::cases() as $role)
                    <flux:select.option :value="$role->value">
                        {{ __(Str::headline($role->value)) }}
                    </flux:select.option>
                @endforeach
            </flux:select>

            {{-- Password setup information --}}
            <div class="flex items-start gap-3 rounded-lg bg-zinc-50 p-4 dark:bg-zinc-800/60">
                <flux:icon.envelope class="mt-0.5 size-5 shrink-0 text-zinc-500 dark:text-zinc-400"/>

                <div class="space-y-1">
                    <p class="text-sm font-medium text-zinc-900 dark:text-zinc-100">
                        {{ __('Password setup') }}
                    </p>

                    <p class="text-sm text-zinc-600 dark:text-zinc-400">
                        {{ __('A password setup link will be sent by email. The user must verify their email address before accessing protected features.') }}
                    </p>
                </div>
            </div>

            <flux:separator/>

            {{-- Form actions --}}
            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                <flux:button
                    variant="ghost"
                    :href="route('users.index')"
                    wire:navigate
                >
                    {{ __('Cancel') }}
                </flux:button>

                <flux:button
                    type="submit"
                    variant="primary"
                    icon="plus"
                    wire:loading.attr="disabled"
                    wire:target="createUser"
                >
                    {{ __('Create user') }}
                </flux:button>
            </div>
        </form>
    </div>
</section>
