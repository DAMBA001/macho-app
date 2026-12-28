<div class="sticky top-0 z-30 flex h-16 items-center justify-between gap-3 border-b border-white/10 bg-slate-950/95 px-4 text-white backdrop-blur-xl lg:hidden">
    @include('layouts.partials.brand')

    <button type="button"
            x-ref="toggle"
            @click="show()"
            aria-controls="console-sidebar"
            :aria-expanded="open.toString()"
            aria-expanded="false"
            aria-label="Open navigation"
            class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-slate-300 transition hover:bg-white/10 hover:text-white">
        <svg class="h-6 w-6" stroke="currentColor" fill="none" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
        </svg>
    </button>
</div>

<div x-show="open" x-cloak x-transition.opacity @click="close()" class="fixed inset-0 z-40 bg-slate-950/70 lg:hidden" aria-hidden="true"></div>

<aside id="console-sidebar"
       x-ref="sidebar"
       :class="open ? 'macho-sidebar-open' : ''"
       class="macho-sidebar fixed inset-y-0 left-0 z-50 flex w-72 max-w-[85vw] flex-col border-r border-white/10 bg-slate-950 text-white lg:w-60">
    <div class="macho-sidebar-brand flex h-16 shrink-0 items-center justify-between gap-2 border-b border-white/10 px-4">
        @include('layouts.partials.brand')

        <button type="button"
                x-ref="closeButton"
                @click="close()"
                aria-label="Close navigation"
                class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-slate-300 hover:bg-white/10 hover:text-white lg:hidden">
            <svg class="h-5 w-5" stroke="currentColor" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
            </svg>
        </button>
    </div>

    @if (\Illuminate\Support\Facades\Route::has('search.index') && $user->account_id !== null)
        <form method="GET" action="{{ route('search.index') }}" role="search" class="shrink-0 px-3 pt-3">
            <label for="console-search" class="sr-only">Search</label>
            <input id="console-search" name="q" type="search" maxlength="100" placeholder="Search" value="{{ request()->routeIs('search.*') && is_string(request('q')) ? request('q') : '' }}"
                   class="block w-full rounded-lg border-white/10 bg-white/10 text-sm text-white placeholder:text-slate-400 focus:border-cyan-400 focus:ring-cyan-400">
        </form>
    @endif

    <nav aria-label="Main navigation" x-ref="nav" class="min-h-0 flex-1 space-y-4 overflow-y-auto overscroll-contain px-3 py-3">
        @foreach ($navigation as $group)
            <div>
                @if ($group['label'])
                    <p class="mb-1.5 px-3 text-[11px] font-black uppercase tracking-[0.18em] text-slate-500">{{ __($group['label']) }}</p>
                @endif
                <ul class="space-y-0.5">
                    @foreach ($group['items'] as $item)
                        <li>
                            <a href="{{ $item['url'] }}"
                               @if ($item['active']) aria-current="page" @endif
                               class="macho-sidebar-link {{ $item['active'] ? 'macho-sidebar-link-active' : '' }}">
                                @include('workspace.partials.icon', ['name' => $item['icon'], 'class' => 'h-5 w-5 shrink-0'])
                                <span class="min-w-0 flex-1 truncate">{{ __($item['label']) }}</span>
                                @if ($item['badge'] > 0)
                                    <span class="rounded-full bg-red-500 px-1.5 py-0.5 text-xs font-black text-white">{{ $item['badge'] }}</span>
                                @endif
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    </nav>

    <div class="shrink-0 border-t border-white/10 px-3 py-2">
        <div class="px-3 pb-1.5">
            <div class="truncate text-sm font-bold text-white">{{ $user->name }}</div>
            <div class="truncate text-xs text-slate-400"><span class="capitalize text-cyan-300">{{ $user->role ?? 'viewer' }}</span> · {{ $user->email }}</div>
        </div>

        @if ($user->is_platform_admin && $user->isActiveStaff() && \Illuminate\Support\Facades\Route::has('platform.index'))
            <a href="{{ route('platform.index') }}"
               @if (request()->routeIs('platform.*')) aria-current="page" @endif
               class="macho-sidebar-link {{ request()->routeIs('platform.*') ? 'macho-sidebar-link-active' : '' }}">
                @include('workspace.partials.icon', ['name' => 'shield', 'class' => 'h-5 w-5 shrink-0'])
                {{ __('Platform admin') }}
            </a>
        @endif

        <a href="{{ route('profile.edit') }}"
           @if (request()->routeIs('profile.*')) aria-current="page" @endif
           class="macho-sidebar-link {{ request()->routeIs('profile.*') ? 'macho-sidebar-link-active' : '' }}">
            @include('workspace.partials.icon', ['name' => 'profile', 'class' => 'h-5 w-5 shrink-0'])
            {{ __('Profile') }}
        </a>

        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="macho-sidebar-link w-full">
                @include('workspace.partials.icon', ['name' => 'logout', 'class' => 'h-5 w-5 shrink-0'])
                {{ __('Log Out') }}
            </button>
        </form>
    </div>
</aside>
