<?php

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Login;

class StoreSessionVersion
{
    public function handle(Login $event): void
    {
        if ($event->guard !== 'web') {
            return;
        }

        if (! $event->user instanceof User || ! $event->user->is_active) {
            return;
        }

        session()->put('auth.session_version', $event->user->session_version);
    }
}
