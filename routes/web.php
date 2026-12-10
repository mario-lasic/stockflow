<?php

use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')
    ->name('home');

Route::middleware(['auth', 'verified'])
    ->group(function () {
        Route::view('dashboard', 'dashboard')
            ->name('dashboard');

        Route::get('/users/create', fn () => 'Create user')
            ->name('users.create')
            ->can('create', User::class);

        Route::livewire('/users', 'pages::users.index')
            ->name('users.index')
            ->can('viewAny', User::class);
    });

require __DIR__.'/settings.php';
