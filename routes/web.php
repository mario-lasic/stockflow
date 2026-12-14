<?php

use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')
    ->name('home');

Route::model('warehouse', Warehouse::class);

Route::middleware(['auth', 'verified'])
    ->group(function () {
        Route::view('dashboard', 'dashboard')
            ->name('dashboard');

        Route::livewire('/users/create', 'pages::users.create')
            ->name('users.create')
            ->can('create', User::class);

        Route::livewire('/users', 'pages::users.index')
            ->name('users.index')
            ->can('viewAny', User::class);

        Route::livewire('/users/{userId}/warehouses', 'pages::users.warehouses')
            ->name('users.warehouses')
            ->whereNumber('userId')
            ->can('manage', Warehouse::class);

        Route::livewire('/warehouses/create', 'pages::warehouses.create')
            ->name('warehouses.create')
            ->can('create', Warehouse::class);

        Route::livewire('/warehouses/{warehouse}/edit', 'pages::warehouses.edit')
            ->name('warehouses.edit')
            ->can('update', 'warehouse');

        Route::livewire('/warehouses/{warehouseId}', 'pages::warehouses.show')
            ->name('warehouses.show')
            ->whereNumber('warehouseId')
            ->can('viewAny', Warehouse::class);

        Route::livewire('/warehouses', 'pages::warehouses.index')
            ->name('warehouses.index')
            ->can('viewAny', Warehouse::class);
    });

require __DIR__.'/settings.php';
