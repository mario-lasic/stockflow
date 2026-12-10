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

<section>
    <h1>Create user</h1>

    <form wire:submit="createUser">
        <flux:input wire:model="name" label="Name"/>

        <flux:input wire:model="email" label="Email" type="email"/>

        <flux:select wire:model="role" label="Role">
            <flux:select.option value="">Select a role</flux:select.option>

            @foreach (UserRole::cases() as $role)
                <flux:select.option :value="$role->value">
                    {{ Str::headline($role->value) }}
                </flux:select.option>
            @endforeach
        </flux:select>

        <flux:button type="submit" variant="primary">
            Create user
        </flux:button>
    </form>
</section>
