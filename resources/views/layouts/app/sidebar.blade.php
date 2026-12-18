<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        <a href="#main-content" class="sr-only focus:not-sr-only focus:fixed focus:start-2 focus:top-2 focus:z-50 focus:rounded focus:bg-white focus:px-3 focus:py-2 focus:text-sm focus:text-black focus:shadow">{{ __('vet.common.skip') }}</a>
        <flux:sidebar sticky collapsible="mobile" class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ route('dashboard') }}" wire:navigate />
                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

            @php($branches = app(\App\Support\CurrentClinic::class)->allowedBranches())
            @if ($branches->count() > 1)
                <form method="POST" action="{{ route('branch.switch') }}" class="px-2">
                    @csrf
                    <label class="mb-1 block text-xs text-zinc-500" for="branch-switch">{{ __('branches.working_in') }}</label>
                    <select id="branch-switch" name="branch_id" onchange="this.form.submit()" class="w-full rounded-lg border border-zinc-200 bg-white px-2 py-1.5 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                        @foreach ($branches as $b)
                            <option value="{{ $b->id }}" @selected($b->id === app(\App\Support\CurrentClinic::class)->branch()->id)>{{ $b->name }}</option>
                        @endforeach
                    </select>
                </form>
            @endif

            {{-- Navigation from SPEC 8; each item shows only to roles that may open it. --}}
            <flux:sidebar.nav>
                <flux:sidebar.group :heading="__('vet.nav.clinic')" class="grid">
                    <flux:sidebar.item icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                        {{ __('vet.nav.today') }}
                    </flux:sidebar.item>
                    @can('appointments.view')
                        <flux:sidebar.item icon="calendar-days" :href="route('calendar')" :current="request()->routeIs('calendar*')" wire:navigate>
                            {{ __('vet.nav.calendar') }}
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="queue-list" :href="route('appointments.queue')" :current="request()->routeIs('appointments.queue')" wire:navigate>
                            {{ __('vet.nav.queue') }}
                        </flux:sidebar.item>
                    @endcan
                    @can('owners.view')
                        <flux:sidebar.item icon="users" :href="route('owners.index')" :current="request()->routeIs('owners.*')" wire:navigate>
                            {{ __('vet.nav.owners') }}
                        </flux:sidebar.item>
                    @endcan
                    @can('reminders.view')
                        <flux:sidebar.item icon="bell" :href="route('reminders.index')" :current="request()->routeIs('reminders.*')" wire:navigate>
                            {{ __('vet.nav.reminders') }}
                        </flux:sidebar.item>
                    @endcan
                    @can('inventory.view')
                        <flux:sidebar.item icon="archive-box" :href="route('inventory.index')" :current="request()->routeIs('inventory.*')" wire:navigate>
                            {{ __('vet.nav.inventory') }}
                        </flux:sidebar.item>
                    @endcan
                    @can('billing.view')
                        <flux:sidebar.item icon="banknotes" :href="route('billing.index')" :current="request()->routeIs('billing.*')" wire:navigate>
                            {{ __('vet.nav.billing') }}
                        </flux:sidebar.item>
                    @endcan
                    <flux:sidebar.item icon="chart-bar" :href="route('reports.index')" :current="request()->routeIs('reports.*')" wire:navigate>
                        {{ __('vet.nav.reports') }}
                    </flux:sidebar.item>
                    @can('announcements.manage')
                        <flux:sidebar.item icon="megaphone" :href="route('admin.announcements')" :current="request()->routeIs('admin.announcements')" wire:navigate>
                            {{ __('vet.nav.announcements') }}
                        </flux:sidebar.item>
                    @endcan
                    @can('settings.manage')
                        <flux:sidebar.item icon="cog-6-tooth" :href="route('admin.settings')" :current="request()->routeIs('admin.settings')" wire:navigate>
                            {{ __('vet.nav.settings') }}
                        </flux:sidebar.item>
                    @endcan
                </flux:sidebar.group>

                @canany(['staff.manage', 'access-log.view'])
                    <flux:sidebar.group :heading="__('vet.nav.admin')" class="grid">
                        @can('staff.manage')
                            <flux:sidebar.item icon="building-storefront" :href="route('admin.branches')" :current="request()->routeIs('admin.branches')" wire:navigate>
                                {{ __('branches.nav') }}
                            </flux:sidebar.item>
                            <flux:sidebar.item icon="identification" :href="route('admin.staff')" :current="request()->routeIs('admin.staff')" wire:navigate>
                                {{ __('vet.nav.staff') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('settings.manage')
                            @if (config('vet.lab_panels'))
                                <flux:sidebar.item icon="beaker" :href="route('admin.lab-templates')" :current="request()->routeIs('admin.lab-templates')" wire:navigate>
                                    {{ __('vet.nav.lab_templates') }}
                                </flux:sidebar.item>
                            @endif
                            <flux:sidebar.item icon="tag" :href="route('admin.services')" :current="request()->routeIs('admin.services')" wire:navigate>
                                {{ __('vet.nav.services') }}
                            </flux:sidebar.item>
                            <flux:sidebar.item icon="eye-dropper" :href="route('admin.vaccines')" :current="request()->routeIs('admin.vaccines')" wire:navigate>
                                {{ __('vet.nav.vaccines') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('reminders.manage')
                            <flux:sidebar.item icon="chat-bubble-left-ellipsis" :href="route('admin.sms')" :current="request()->routeIs('admin.sms')" wire:navigate>
                                {{ __('vet.nav.sms') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('data-requests.manage')
                            <flux:sidebar.item icon="lock-closed" :href="route('admin.data-requests')" :current="request()->routeIs('admin.data-requests*')" wire:navigate>
                                {{ __('vet.nav.data_requests') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('import.run')
                            <flux:sidebar.item icon="arrow-down-tray" :href="route('admin.import')" :current="request()->routeIs('admin.import*')" wire:navigate>
                                {{ __('vet.nav.import') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('access-log.view')
                            <flux:sidebar.item icon="shield-check" :href="route('admin.access-log')" :current="request()->routeIs('admin.access-log')" wire:navigate>
                                {{ __('vet.nav.access_log') }}
                            </flux:sidebar.item>
                        @endcan
                    </flux:sidebar.group>
                @endcanany
            </flux:sidebar.nav>

            <flux:spacer />

            <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" />
        </flux:sidebar>

        <!-- Mobile User Menu -->
        <flux:header class="lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <flux:spacer />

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

                    <flux:menu.separator />

                    <flux:menu.radio.group>
                        <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                            {{ __('Settings') }}
                        </flux:menu.item>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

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

        {{-- Online only (SPEC 3.9): warn clearly when the connection drops. --}}
        <div
            x-data="{ online: navigator.onLine }"
            x-on:online.window="online = true"
            x-on:offline.window="online = false"
            x-show="! online"
            x-cloak
            role="alert"
            class="fixed inset-x-0 top-0 z-50 bg-amber-500 px-4 py-2 text-center text-sm font-medium text-black"
        >
            {{ __('vet.common.offline') }}
        </div>

        {{ $slot }}

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
