<a href="{{ route('dashboard') }}" class="flex min-w-0 items-center gap-3" data-workspace-brand>
    @if ($workspace?->logoUrl())
        <img src="{{ $workspace->logoUrl() }}" alt="{{ $workspace->displayName() }} logo" class="h-10 w-10 shrink-0 rounded-xl bg-white object-contain p-0.5 ring-1 ring-white/20">
    @elseif ($workspace)
        <span class="macho-brand-mark inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-base font-black" aria-hidden="true">
            {{ mb_strtoupper(mb_substr(trim($workspace->displayName()), 0, 1)) ?: 'M' }}
        </span>
    @else
        <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-cyan-300/25 via-blue-500/20 to-violet-500/25 ring-1 ring-violet-300/30">
            <x-application-logo class="block h-7 w-auto fill-current text-cyan-300" />
        </span>
    @endif
    <span class="min-w-0">
        <span class="block truncate text-sm font-black tracking-wide text-white">{{ $workspace?->displayName() ?? 'MACHO APP' }}</span>
        <span class="block truncate text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-400">{{ $workspace ? 'MACHO APP' : 'Network Ops' }}</span>
    </span>
</a>
