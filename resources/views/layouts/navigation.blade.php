<nav x-data="{ open: false }" class="sticky top-0 z-40 border-b border-white/10 bg-slate-950/85 text-white shadow-2xl shadow-slate-950/30 backdrop-blur-xl">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="flex justify-between h-16">
            <div class="flex">
                <div class="shrink-0 flex items-center">
                    <a href="{{ route('dashboard') }}" class="flex items-center gap-3">
                        <span class="inline-flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br from-cyan-300/25 via-blue-500/20 to-violet-500/25 ring-1 ring-violet-300/30 shadow-lg shadow-violet-950/40">
                            <x-application-logo class="block h-7 w-auto fill-current text-cyan-300" />
                        </span>
                        <span class="hidden lg:block">
                            <span class="block text-sm font-black tracking-wide text-white">MACHO APP</span>
                            <span class="block text-[11px] font-semibold uppercase tracking-[0.18em] text-cyan-300">Network Ops</span>
                        </span>
                    </a>
                </div>

                @php
                    $navPermissions = app(\App\Services\RolePermissionService::class);
                    $navCanReadMonitoring = $navPermissions->canReadOperationalData(Auth::user());
                    $navUnreadAlertCount = $navCanReadMonitoring && Auth::user()->account
                        ? app(\App\Services\AlertService::class)->unreadCount(Auth::user()->account)
                        : 0;
                @endphp

                <div class="hidden xl:-my-px xl:ms-8 xl:flex xl:items-center xl:gap-x-1">
                    <x-nav-link :href="route('dashboard')" :active="request()->routeIs('dashboard')">
                        {{ __('Dashboard') }}
                    </x-nav-link>

                    @if ($navCanReadMonitoring)
                    <x-nav-link :href="route('sites.index')" :active="request()->routeIs('sites.*')">
                        {{ __('Sites') }}
                    </x-nav-link>

                    <x-nav-link :href="route('access-points.index')" :active="request()->routeIs('access-points.*')">
                        {{ __('APs') }}
                    </x-nav-link>

                    <x-nav-link :href="route('chains.index')" :active="request()->routeIs('chains.*')">
                        {{ __('Chains') }}
                    </x-nav-link>

                    <x-nav-link :href="route('scans.index')" :active="request()->routeIs('scans.*')">
                        {{ __('Scans') }}
                    </x-nav-link>

                    <x-nav-link :href="route('faults.index')" :active="request()->routeIs('faults.*')">
                        {{ __('Faults') }}
                    </x-nav-link>

                    <x-nav-link :href="route('activity.index')" :active="request()->routeIs('activity.*')">
                        {{ __('Activity') }}
                    </x-nav-link>

                    <x-nav-link :href="route('alerts.index')" :active="request()->routeIs('alerts.*')">
                        {{ __('Alerts') }}
                        @if ($navUnreadAlertCount > 0)
                            <span class="ms-1 rounded-full bg-red-500 px-1.5 py-0.5 text-xs font-black text-white shadow-[0_0_12px_rgba(139,92,246,.55)]">
                                {{ $navUnreadAlertCount }}
                            </span>
                        @endif
                    </x-nav-link>

                    <x-nav-link :href="route('reports.index')" :active="request()->routeIs('reports.*')">
                        {{ __('Reports') }}
                    </x-nav-link>
                    @endif

                    @if ($navPermissions->canManageOperationalData(Auth::user()))
                        <x-nav-link :href="route('scanner-readiness.index')" :active="request()->routeIs('scanner-readiness.*')">
                            {{ __('Scanner Readiness') }}
                        </x-nav-link>
                    @endif

                    @if ($navPermissions->canViewTeam(Auth::user()))
                        <x-nav-link :href="route('team.index')" :active="request()->routeIs('team.*')">
                            {{ __('Team') }}
                        </x-nav-link>
                    @endif

                    @if ($navPermissions->canManageBilling(Auth::user()))
                        <x-nav-link :href="route('billing.index')" :active="request()->routeIs('billing.*')">
                            {{ __('Billing') }}
                        </x-nav-link>
                    @endif
                </div>
            </div>

            <div class="hidden xl:flex xl:items-center xl:ms-6">
                <x-dropdown align="right" width="48">
                    <x-slot name="trigger">
                        <button class="inline-flex items-center rounded-xl border border-white/10 bg-white/5 px-3 py-2 text-sm font-bold leading-4 text-white transition hover:border-cyan-300/30 hover:bg-white/10 focus:outline-none">
                            <div class="text-left">
                                <div>{{ Auth::user()->name }}</div>
                                <div class="mt-0.5 text-[11px] uppercase tracking-[0.14em] text-cyan-300">{{ Auth::user()->role ?? 'viewer' }} access</div>
                            </div>

                            <div class="ms-1">
                                <svg class="fill-current h-4 w-4"
                                     xmlns="http://www.w3.org/2000/svg"
                                     viewBox="0 0 20 20">
                                    <path fill-rule="evenodd"
                                          d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                          clip-rule="evenodd" />
                                </svg>
                            </div>
                        </button>
                    </x-slot>

                    <x-slot name="content">
                        <x-dropdown-link :href="route('profile.edit')">
                            {{ __('Profile') }}
                        </x-dropdown-link>

                        <form method="POST" action="{{ route('logout') }}">
                            @csrf

                            <x-dropdown-link :href="route('logout')"
                                             onclick="event.preventDefault(); this.closest('form').submit();">
                                {{ __('Log Out') }}
                            </x-dropdown-link>
                        </form>
                    </x-slot>
                </x-dropdown>
            </div>

            <div class="-me-2 flex items-center xl:hidden">
                <button @click="open = ! open"
                        class="inline-flex items-center justify-center rounded-lg p-2 text-slate-300 transition hover:bg-white/10 hover:text-white focus:outline-none focus:bg-white/10 focus:text-white">
                    <svg class="h-6 w-6" stroke="currentColor" fill="none" viewBox="0 0 24 24">
                        <path :class="{ 'hidden': open, 'inline-flex': ! open }"
                              class="inline-flex"
                              stroke-linecap="round"
                              stroke-linejoin="round"
                              stroke-width="2"
                              d="M4 6h16M4 12h16M4 18h16" />
                        <path :class="{ 'hidden': ! open, 'inline-flex': open }"
                              class="hidden"
                              stroke-linecap="round"
                              stroke-linejoin="round"
                              stroke-width="2"
                              d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
        </div>
    </div>

    <div :class="{ 'block': open, 'hidden': ! open }" class="hidden border-t border-white/10 bg-slate-950 xl:hidden">
        <div class="space-y-1 px-4 pb-3 pt-3">
            <x-responsive-nav-link :href="route('dashboard')" :active="request()->routeIs('dashboard')">
                {{ __('Dashboard') }}
            </x-responsive-nav-link>

            @if ($navCanReadMonitoring)
            <x-responsive-nav-link :href="route('sites.index')" :active="request()->routeIs('sites.*')">
                {{ __('Sites') }}
            </x-responsive-nav-link>

            <x-responsive-nav-link :href="route('access-points.index')" :active="request()->routeIs('access-points.*')">
                {{ __('APs') }}
            </x-responsive-nav-link>

            <x-responsive-nav-link :href="route('chains.index')" :active="request()->routeIs('chains.*')">
                {{ __('Chains') }}
            </x-responsive-nav-link>

            <x-responsive-nav-link :href="route('scans.index')" :active="request()->routeIs('scans.*')">
                {{ __('Scans') }}
            </x-responsive-nav-link>

            <x-responsive-nav-link :href="route('faults.index')" :active="request()->routeIs('faults.*')">
                {{ __('Faults') }}
            </x-responsive-nav-link>

            <x-responsive-nav-link :href="route('activity.index')" :active="request()->routeIs('activity.*')">
                {{ __('Activity') }}
            </x-responsive-nav-link>

            <x-responsive-nav-link :href="route('alerts.index')" :active="request()->routeIs('alerts.*')">
                {{ __('Alerts') }}
                @if ($navUnreadAlertCount > 0)
                    <span class="ms-1 rounded-full bg-red-500 px-1.5 py-0.5 text-xs font-black text-white">
                        {{ $navUnreadAlertCount }}
                    </span>
                @endif
            </x-responsive-nav-link>

            <x-responsive-nav-link :href="route('reports.index')" :active="request()->routeIs('reports.*')">
                {{ __('Reports') }}
            </x-responsive-nav-link>
            @endif

            @if ($navPermissions->canManageOperationalData(Auth::user()))
                <x-responsive-nav-link :href="route('scanner-readiness.index')" :active="request()->routeIs('scanner-readiness.*')">
                    {{ __('Scanner Readiness') }}
                </x-responsive-nav-link>
            @endif

            @if ($navPermissions->canViewTeam(Auth::user()))
                <x-responsive-nav-link :href="route('team.index')" :active="request()->routeIs('team.*')">
                    {{ __('Team') }}
                </x-responsive-nav-link>
            @endif

            @if ($navPermissions->canManageBilling(Auth::user()))
                <x-responsive-nav-link :href="route('billing.index')" :active="request()->routeIs('billing.*')">
                    {{ __('Billing') }}
                </x-responsive-nav-link>
            @endif
        </div>

        <div class="border-t border-white/10 pb-1 pt-4">
            <div class="px-4">
                <div class="text-base font-bold text-white">{{ Auth::user()->name }}</div>
                <div class="text-sm font-medium text-slate-400">{{ Auth::user()->email }} · {{ ucfirst(Auth::user()->role ?? 'viewer') }}</div>
            </div>

            <div class="mt-3 space-y-1">
                <x-responsive-nav-link :href="route('profile.edit')">
                    {{ __('Profile') }}
                </x-responsive-nav-link>

                <form method="POST" action="{{ route('logout') }}">
                    @csrf

                    <x-responsive-nav-link :href="route('logout')"
                                           onclick="event.preventDefault(); this.closest('form').submit();">
                        {{ __('Log Out') }}
                    </x-responsive-nav-link>
                </form>
            </div>
        </div>
    </div>
</nav>
