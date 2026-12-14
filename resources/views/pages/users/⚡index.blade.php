<?php

use App\Actions\Users\ChangeUserRole;
use App\Actions\Users\DeactivateUser;
use App\Actions\Users\ReactivateUser;
use App\Enums\UserRole;
use App\Exceptions\Users\LastEligibleAdministratorException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Users')] class extends Component {
    use WithPagination;

    public function deactivateUser(int $id): void
    {
        $this->updateAccount($id, fn (User $actor, User $target) => app(DeactivateUser::class)->handle($actor, $target));
    }

    public function reactivateUser(int $id): void
    {
        $this->updateAccount($id, fn (User $actor, User $target) => app(ReactivateUser::class)->handle($actor, $target));
    }

    public function changeUserRole(int $id, string $role): void
    {
        $this->updateAccount($id, function (User $actor, User $target) use ($role): void {
            $selectedRole = UserRole::tryFrom($role);
            if ($selectedRole === null) {
                throw ValidationException::withMessages(['account' => 'The selected role is invalid.']);
            }

            app(ChangeUserRole::class)->handle($actor, $target, $selectedRole);
        });
    }

    private function updateAccount(int $id, Closure $change): void
    {
        Gate::authorize('viewAny', User::class);
        $actor = Auth::user();
        $target = User::query()->findOrFail($id);
        $this->resetErrorBag('account');

        try {
            $change($actor, $target);
        } catch (LastEligibleAdministratorException) {
            $this->addError('account', 'At least one active, verified administrator must remain.');
            return;
        }

        if ($actor->is($target) && ! $target->isEligibleAdministrator()) {
            $this->redirectRoute('dashboard');
            return;
        }

        session()->flash('account_status', 'Account updated.');
    }


    #[Computed]
    public function users(): LengthAwarePaginator
    {
        Gate::authorize('viewAny', User::class);
        return User::orderBy('name', 'asc')
            ->orderBy('id', 'asc')
            ->paginate(perPage: 15);
    }
};
?>


<section class="w-full space-y-6">
    {{-- Page header --}}
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">
                {{ __('Users') }}
            </flux:heading>

            <flux:subheading>
                {{ __('Manage user accounts and access.') }}
            </flux:subheading>
        </div>

        <flux:button
            variant="primary"
            icon="plus"
            :href="route('users.create')"
            wire:navigate
        >
            {{ __('Create user') }}
        </flux:button>
    </div>


    {{-- User creation feedback --}}
    @if (session('user_creation_status') === 'setup_sent')
        <div
            role="status"
            class="flex items-start gap-3 rounded-xl border border-green-200 bg-green-50 p-4 text-green-800 dark:border-green-800 dark:bg-green-950/30 dark:text-green-300"
        >
            <flux:icon.check-circle class="mt-0.5 size-5 shrink-0"/>

            <div class="space-y-1">
                <p class="font-medium">
                    {{ __('User created successfully') }}
                </p>

                <p class="text-sm">
                    {{ __('The password setup link has been sent.') }}
                </p>
            </div>
        </div>
    @elseif (session('user_creation_status') === 'setup_failed')
        <div
            role="alert"
            class="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-amber-800 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-300"
        >
            <flux:icon.exclamation-triangle class="mt-0.5 size-5 shrink-0"/>

            <div class="space-y-1">
                <p class="font-medium">
                    {{ __('User created with a warning') }}
                </p>

                <p class="text-sm">
                    {{ __('The password setup link could not be sent. The user can request a password reset from the sign-in page.') }}
                </p>
            </div>
        </div>
    @endif


    @error('account')
        <p role="alert" class="text-red-700 dark:text-red-400">{{ $message }}</p>
    @enderror
    @if (session('account_status') && ! $errors->has('account'))
        <p role="status">{{ session('account_status') }}</p>
    @endif

    {{-- User directory --}}
    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">

        {{-- Directory header --}}
        <div class="border-b border-zinc-200 p-4 sm:p-6 dark:border-zinc-700">
            <flux:heading size="lg">
                {{ __('User directory') }}
            </flux:heading>

            <flux:subheading>
                {{ trans_choice(
                    ':count registered user|:count registered users',
                    $this->users->total(),
                    ['count' => $this->users->total()]
                ) }}
            </flux:subheading>
        </div>

        {{-- User table --}}
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800/50">
                <tr class="text-zinc-500 dark:text-zinc-400">
                    <th scope="col" class="px-4 py-3 font-medium sm:px-6">
                        {{ __('User') }}
                    </th>

                    <th scope="col" class="px-4 py-3 font-medium">
                        {{ __('Role') }}
                    </th>

                    <th scope="col" class="px-4 py-3 font-medium">
                        {{ __('Activity') }}
                    </th>

                    <th scope="col" class="px-4 py-3 font-medium sm:px-6">
                        {{ __('Verification') }}
                    </th>
                    <th scope="col" class="px-4 py-3 font-medium">{{ __('Actions') }}</th>
                </tr>
                </thead>

                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                @forelse ($this->users as $user)
                    <tr
                        wire:key="user-{{ $user->id }}"
                        data-test="user-{{ $user->id }}"
                        class="transition-colors hover:bg-zinc-50 dark:hover:bg-zinc-800/40"
                    >
                        {{-- Identity --}}
                        <td class="px-4 py-4 sm:px-6">
                            <div class="flex items-center gap-3">
                                <flux:avatar
                                    circle
                                    :initials="$user->initials()"
                                />

                                <div class="min-w-0">
                                    <p class="break-words font-medium text-zinc-900 dark:text-zinc-100">
                                        {{ $user->name }}
                                    </p>

                                    <p class="break-all text-xs text-zinc-500 dark:text-zinc-400">
                                        {{ $user->email }}
                                    </p>
                                </div>
                            </div>
                        </td>

                        {{-- Role --}}
                        <td class="whitespace-nowrap px-4 py-4">
                            <flux:badge
                                size="sm"
                                :color="match ($user->role) {
                                        \App\Enums\UserRole::Admin => 'violet',
                                        \App\Enums\UserRole::Manager => 'blue',
                                        \App\Enums\UserRole::Operator => 'zinc',
                                    }"
                            >
                                {{ __(Str::headline($user->role->value)) }}
                            </flux:badge>
                        </td>

                        {{-- Account activity --}}
                        <td class="whitespace-nowrap px-4 py-4">
                                <span data-test="account-activity">
                                    <flux:badge
                                        size="sm"
                                        :color="$user->is_active ? 'green' : 'zinc'"
                                    >
                                        {{ $user->is_active ? __('Active') : __('Inactive') }}
                                    </flux:badge>
                                </span>
                        </td>

                        {{-- Email verification --}}
                        <td class="whitespace-nowrap px-4 py-4 sm:px-6">
                                <span data-test="email-verification">
                                    <flux:badge
                                        size="sm"
                                        :color="$user->hasVerifiedEmail() ? 'green' : 'amber'"
                                    >
                                        {{ $user->hasVerifiedEmail() ? __('Verified') : __('Unverified') }}
                                    </flux:badge>
                                </span>
                        </td>
                        <td class="whitespace-nowrap px-4 py-4">
                            <details>
                                <summary class="cursor-pointer font-medium">{{ __('Manage access') }}</summary>
                                <div class="mt-2 flex flex-col items-start gap-2">
                                    @can('assignWarehouses', $user)
                                        <a class="underline" href="{{ route('users.warehouses', ['userId' => $user->id]) }}" wire:navigate>{{ __('Warehouse assignments') }}</a>
                                    @endcan
                                    @foreach (\App\Enums\UserRole::cases() as $role)
                                        @if ($role !== $user->role)
                                            <button type="button" class="underline" wire:click="changeUserRole({{ $user->id }}, '{{ $role->value }}')" wire:confirm="{{ __('Change the role for :name?', ['name' => $user->name]) }}">
                                                {{ __('Change to :role', ['role' => Str::headline($role->value)]) }}
                                            </button>
                                        @endif
                                    @endforeach
                                    @if ($user->is_active)
                                        <button type="button" class="text-red-700 dark:text-red-400" wire:click="deactivateUser({{ $user->id }})" wire:confirm="{{ __('Deactivate :name?', ['name' => $user->name]) }}">{{ __('Deactivate') }}</button>
                                    @else
                                        <button type="button" class="underline" wire:click="reactivateUser({{ $user->id }})" wire:confirm="{{ __('Reactivate :name?', ['name' => $user->name]) }}">{{ __('Reactivate') }}</button>
                                    @endif
                                </div>
                            </details>
                        </td>

                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-6 py-12 text-center">
                            <flux:icon.users class="mx-auto mb-3 size-8 text-zinc-400"/>

                            <flux:heading>
                                {{ __('No users found') }}
                            </flux:heading>

                            <flux:subheading>
                                {{ __('There are no users to display.') }}
                            </flux:subheading>
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>

        {{-- Pagination --}}
        @if ($this->users->hasPages())
            <div class="border-t border-zinc-200 p-4 sm:px-6 dark:border-zinc-700">
                {{ $this->users->links() }}
            </div>
        @endif
    </div>
</section>
