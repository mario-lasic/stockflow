<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')
    ->name('home');

Route::model('warehouse', Warehouse::class);
Route::model('product', Product::class);
Route::model('category', Category::class);
Route::model('supplier', Supplier::class);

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

        Route::livewire('/receipts', 'pages::receipts.index')
            ->name('receipts.index')
            ->can('viewAny', StockDocument::class);

        Route::livewire('/receipts/create', 'pages::receipts.form')
            ->name('receipts.create')
            ->can('create', StockDocument::class);

        Route::livewire('/receipts/{receiptId}/edit', 'pages::receipts.form')
            ->name('receipts.edit')
            ->whereNumber('receiptId')
            ->can('viewAny', StockDocument::class);

        Route::livewire('/receipts/{receiptId}', 'pages::receipts.show')
            ->name('receipts.show')
            ->whereNumber('receiptId')
            ->can('viewAny', StockDocument::class);

        Route::livewire('/issues', 'pages::issues.index')
            ->name('issues.index')
            ->can('viewAny', StockDocument::class);

        Route::livewire('/issues/create', 'pages::issues.form')
            ->name('issues.create')
            ->can('create', StockDocument::class);

        Route::livewire('/issues/{issueId}/edit', 'pages::issues.form')
            ->name('issues.edit')
            ->whereNumber('issueId')
            ->can('viewAny', StockDocument::class);

        Route::livewire('/issues/{issueId}', 'pages::issues.show')
            ->name('issues.show')
            ->whereNumber('issueId')
            ->can('viewAny', StockDocument::class);

        Route::livewire('/inventory', 'pages::inventory.index')
            ->name('inventory.index')
            ->can('viewAny', Warehouse::class);

        Route::livewire('/inventory/minimums', 'pages::inventory.select-minimum')
            ->name('inventory.minimums.select')
            ->can('configureAnyMinimumStock', Warehouse::class);

        Route::livewire('/inventory/minimums/{productId}/{warehouseId}', 'pages::inventory.edit-minimum')
            ->name('inventory.minimums.edit')
            ->whereNumber(['productId', 'warehouseId'])
            ->can('configureAnyMinimumStock', Warehouse::class);

        Route::livewire('/products/create', 'pages::products.create')
            ->name('products.create')
            ->can('create', Product::class);

        Route::livewire('/products/{product}/edit', 'pages::products.edit')
            ->name('products.edit')
            ->can('update', 'product');

        Route::livewire('/products/{product}', 'pages::products.show')
            ->name('products.show')
            ->can('view', 'product');

        Route::livewire('/products', 'pages::products.index')
            ->name('products.index')
            ->can('viewAny', Product::class);

        Route::livewire('/suppliers/create', 'pages::suppliers.create')
            ->name('suppliers.create')
            ->can('create', Supplier::class);

        Route::livewire('/suppliers/{supplier}/edit', 'pages::suppliers.edit')
            ->name('suppliers.edit')
            ->can('update', 'supplier');

        Route::livewire('/suppliers/{supplier}', 'pages::suppliers.show')
            ->name('suppliers.show')
            ->can('view', 'supplier');

        Route::livewire('/suppliers', 'pages::suppliers.index')
            ->name('suppliers.index')
            ->can('viewAny', Supplier::class);

        Route::livewire('/categories/create', 'pages::categories.create')
            ->name('categories.create')
            ->can('create', Category::class);

        Route::livewire('/categories/{category}/edit', 'pages::categories.edit')
            ->name('categories.edit')
            ->can('update', 'category');

        Route::livewire('/categories', 'pages::categories.index')
            ->name('categories.index')
            ->can('viewAny', Category::class);
    });

require __DIR__.'/settings.php';
