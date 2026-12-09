<?php

use App\Actions\Users\UpdateUserPassword;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Security settings')] class extends Component {

    public string $current_password = '';
    public string $password = '';
    public string $password_confirmation = '';

    /**
     * Update the password for the currently authenticated user.
     */
    public function updatePassword(): void
    {
        $user = Auth::user();
        $action = app(UpdateUserPassword::class);

        try {
            $action->handle($user, $this->current_password, $this->password, $this->password_confirmation);
        } finally {
            $this->reset(['current_password', 'password', 'password_confirmation']);
        }
        $this->resetValidation();
        Flux::toast(variant: 'success', text: __('Password updated.'));
    }
}; ?>


<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">
        {{ __('Security settings') }}
    </flux:heading>

    <x-pages::settings.layout
        :heading="__('Update password')"
        :subheading="__('Manage your account password and keep your account secure.')"
    >
        <form
            method="POST"
            wire:submit="updatePassword"
            class="w-full max-w-2xl space-y-6 rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900"
        >
            <div class="flex items-center gap-3">
                <div class="flex size-11 shrink-0 items-center justify-center rounded-lg bg-zinc-100 dark:bg-zinc-800">
                    <flux:icon.shield-check class="size-6" />
                </div>

                <div>
                    <flux:heading size="lg">
                        {{ __('Password security') }}
                    </flux:heading>

                    <flux:text size="sm">
                        {{ __('Choose a strong and unique password.') }}
                    </flux:text>
                </div>
            </div>

            <flux:separator />

            <div class="space-y-5">
                <flux:input
                    wire:model="current_password"
                    :label="__('Current password')"
                    :placeholder="__('Enter current password')"
                    type="password"
                    autocomplete="current-password"
                    required
                    viewable
                />

                <flux:input
                    wire:model="password"
                    :label="__('New password')"
                    :placeholder="__('Enter new password')"
                    :description="__('Use a strong password that you do not use elsewhere.')"
                    type="password"
                    autocomplete="new-password"
                    passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                    required
                    viewable
                />

                <flux:input
                    wire:model="password_confirmation"
                    :label="__('Confirm new password')"
                    :placeholder="__('Confirm new password')"
                    type="password"
                    autocomplete="new-password"
                    passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                    required
                    viewable
                />
            </div>

            <flux:separator />

            <div class="flex justify-end">
                <flux:button
                    variant="primary"
                    type="submit"
                    data-test="update-password-button"
                    wire:loading.attr="disabled"
                    wire:target="updatePassword"
                >
                    {{ __('Update password') }}
                </flux:button>
            </div>
        </form>

        <div class="mt-4 flex items-start gap-2">
            <flux:icon.information-circle
                class="size-5 shrink-0 text-zinc-500"
            />

            <flux:text size="sm">
                {{ __('Changing your password invalidates any previously issued password reset links.') }}
            </flux:text>
        </div>
    </x-pages::settings.layout>
</section>
