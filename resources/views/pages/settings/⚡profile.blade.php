<?php

use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;
use App\Actions\Users\UpdateUserProfile;
use App\Exceptions\Users\LastEligibleAdministratorException;

new #[Title('Profile settings')] class extends Component {
    public string $name = '';
    public string $email = '';
    public string $current_password = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;
    }

    /**
     * Update the profile information for the currently authenticated user.
     */

    public function updateProfileInformation(): void
    {
        $user = Auth::user();
        $action = app(UpdateUserProfile::class);

        try {
            $updatedUser = $action->handle(
                $user,
                $this->name,
                $this->email,
                $this->current_password,
            );
        } catch (LastEligibleAdministratorException) {
            $this->addError(
                'email',
                __('You cannot change your email address because you are the last eligible administrator.'),
            );

            return;
        } finally {
            $this->reset('current_password');
        }

        $this->name = $updatedUser->name;
        $this->email = $updatedUser->email;

        $this->resetValidation();

        if ($updatedUser->wasChanged('email')) {
            $this->redirectRoute('verification.notice');

            return;
        }

        Flux::toast(
            variant: 'success',
            text: __('Profile updated.'),
        );
    }

}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Profile settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Profile')"
                              :subheading="__('Manage your personal information and email address.')">
        <form wire:submit="updateProfileInformation"
              class="w-full max-w-2xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 rounded-xl p-4 sm:p-6 space-y-6">
            @php($authUser = auth()->user())
            <div class="flex items-center gap-4 pb-6 border-b border-zinc-200 dark:border-zinc-700">
                <flux:avatar circle :initials="$authUser->initials()" size="lg"/>

                <div class="min-w-0 flex-1">
                    <flux:heading size="lg" class="truncate">{{ $authUser->name }}</flux:heading>

                    <flux:text class="truncate">{{ $authUser->email }}</flux:text>

                    <flux:text size="sm" class="mt-1">
                        {{ \Illuminate\Support\Str::headline($authUser->role->value) }}
                    </flux:text>
                </div>

                <div class="ml-auto shrink-0 self-center">
                    @if ($authUser->hasVerifiedEmail())
                        <flux:badge color="green" size="sm" icon="check-circle">{{ __('Verified') }}</flux:badge>
                    @else
                        <flux:badge color="amber" size="sm"
                                    icon="exclamation-circle">{{ __('Unverified') }}</flux:badge>
                    @endif
                </div>
            </div>
            <flux:heading size="lg" level="3">
                {{ __('Personal information') }}
            </flux:heading>

            <div>
                <flux:input wire:model="name" :label="__('Name')" type="text" required autocomplete="name"/>
            </div>


            <flux:input
                wire:model="email"
                :label="__('Email address')"
                type="email"
                required
                autocomplete="email"
                :description="__('Changing your email address requires re-verification.')"
            />

            <div>
                <flux:input
                    wire:model="current_password"
                    :label="__('Current password')"
                    type="password"
                    autocomplete="current-password"
                    :description="__('Required only when changing your email address.')"
                    viewable
                />
            </div>

            <div class="flex justify-end border-t border-zinc-200 pt-6 dark:border-zinc-700">
                <flux:button
                    variant="primary"
                    type="submit"
                    data-test="update-profile-button"
                >
                    {{ __('Save changes') }}
                </flux:button>
            </div>
        </form>
    </x-pages::settings.layout>
</section>
