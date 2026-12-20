<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
<head>
    @include('partials.head')
</head>
<body class="min-h-screen bg-white dark:bg-zinc-800">
<flux:sidebar sticky collapsible="mobile"
              class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
    <flux:sidebar.header>
        <x-app-logo :sidebar="true" href="{{ route('dashboard') }}" wire:navigate/>
        <flux:sidebar.collapse class="lg:hidden"/>
    </flux:sidebar.header>


    <flux:sidebar.nav>
        <flux:sidebar.group :heading="__('Platform')" class="grid">
            <flux:sidebar.item
                icon="home"
                :href="route('dashboard')"
                :current="request()->routeIs('dashboard')"
                wire:navigate
            >
                {{ __('Dashboard') }}
            </flux:sidebar.item>
            @can('viewAny', \App\Models\Warehouse::class)
                <flux:sidebar.item icon="clipboard-document-list" :href="route('inventory.index')" :current="request()->routeIs('inventory.*')" data-test="inventory-link" wire:navigate>
                    {{ __('Inventory') }}
                </flux:sidebar.item>
            @endcan
            @can('viewAny', \App\Models\StockDocument::class)
                <flux:sidebar.item icon="document-text" :href="route('receipts.index')" :current="request()->routeIs('receipts.*')" data-test="receipts-link" wire:navigate>
                    {{ __('Receipts') }}
                </flux:sidebar.item>
                <flux:sidebar.item icon="document-text" :href="route('issues.index')" :current="request()->routeIs('issues.*')" data-test="issues-link" wire:navigate>
                    {{ __('Issues') }}
                </flux:sidebar.item>
            @endcan
            @can('viewAny', \App\Models\Product::class)
                <flux:sidebar.item icon="cube" :href="route('products.index')" :current="request()->routeIs('products.*')" data-test="products-link" wire:navigate>
                    {{ __('Products') }}
                </flux:sidebar.item>
            @endcan
            @can('viewAny', \App\Models\Category::class)
                <flux:sidebar.item icon="tag" :href="route('categories.index')" :current="request()->routeIs('categories.*')" data-test="categories-link" wire:navigate>
                    {{ __('Categories') }}
                </flux:sidebar.item>
            @endcan
            @can('viewAny', \App\Models\Supplier::class)
                <flux:sidebar.item icon="building-office-2" :href="route('suppliers.index')" :current="request()->routeIs('suppliers.*')" data-test="suppliers-link" wire:navigate>
                    {{ __('Suppliers') }}
                </flux:sidebar.item>
            @endcan
            @can('viewAny', \App\Models\Warehouse::class)
                @cannot('manage', \App\Models\Warehouse::class)
                    <flux:sidebar.item
                        icon="building-office-2"
                        :href="route('warehouses.index')"
                        :current="request()->routeIs('warehouses.*')"
                        data-test="assigned-warehouses-link"
                        wire:navigate
                    >
                        {{ __('Warehouses') }}
                    </flux:sidebar.item>
                @endcannot
            @endcan
        </flux:sidebar.group>

        @if (auth()->user()->can('viewAny', \App\Models\User::class) || auth()->user()->can('manage', \App\Models\Warehouse::class))
            <flux:sidebar.group :heading="__('Administration')" class="grid">
                @can('viewAny', \App\Models\User::class)
                    <flux:sidebar.item
                        icon="users"
                        :href="route('users.index')"
                        :current="request()->routeIs('users.*')"
                        data-test="administration-users-link"
                        wire:navigate
                    >
                        {{ __('Users') }}
                    </flux:sidebar.item>
                @endcan

                @can('manage', \App\Models\Warehouse::class)
                    <flux:sidebar.item
                        icon="building-office-2"
                        :href="route('warehouses.index')"
                        :current="request()->routeIs('warehouses.*')"
                        data-test="administration-warehouses-link"
                        wire:navigate
                    >
                        {{ __('Warehouses') }}
                    </flux:sidebar.item>
                @endcan
            </flux:sidebar.group>
        @endif
    </flux:sidebar.nav>



    <flux:spacer/>

    <flux:sidebar.nav>
        <flux:sidebar.item icon="folder-git-2" href="https://github.com/laravel/livewire-starter-kit" target="_blank">
            {{ __('Repository') }}
        </flux:sidebar.item>

        <flux:sidebar.item icon="book-open-text" href="https://laravel.com/docs/starter-kits#livewire" target="_blank">
            {{ __('Documentation') }}
        </flux:sidebar.item>
    </flux:sidebar.nav>

    <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name"/>
</flux:sidebar>

<!-- Mobile User Menu -->
<flux:header class="lg:hidden">
    <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left"/>

    <flux:spacer/>

    <flux:dropdown position="top" align="end">
        <flux:profile
            :initials="auth()->user()->initials()"
            icon-trailing="chevron-down"
        />

        <flux:menu>
            <flux:menu.radio.group>
                <div class="p-0 text-sm font-normal">
                    <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                        <flux:avatar
                            :name="auth()->user()->name"
                            :initials="auth()->user()->initials()"
                        />

                        <div class="grid flex-1 text-start text-sm leading-tight">
                            <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                            <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                        </div>
                    </div>
                </div>
            </flux:menu.radio.group>

            <flux:menu.separator/>

            <flux:menu.radio.group>
                <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                    {{ __('Settings') }}
                </flux:menu.item>
            </flux:menu.radio.group>

            <flux:menu.separator/>

            <form method="POST" action="{{ route('logout') }}" class="w-full">
                @csrf
                <flux:menu.item
                    as="button"
                    type="submit"
                    icon="arrow-right-start-on-rectangle"
                    class="w-full cursor-pointer"
                    data-test="logout-button"
                >
                    {{ __('Log out') }}
                </flux:menu.item>
            </form>
        </flux:menu>
    </flux:dropdown>
</flux:header>

{{ $slot }}

@persist('toast')
<flux:toast.group>
    <flux:toast/>
</flux:toast.group>
@endpersist

@fluxScripts
</body>
</html>
