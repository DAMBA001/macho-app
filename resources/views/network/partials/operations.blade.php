@php
    $reading = $health['reading'];
    $megabytes = fn ($bytes) => number_format($bytes / 1_000_000).' MB';
@endphp

<div class="grid gap-6 lg:grid-cols-2">
    <x-ui.card title="Health" subtitle="{{ $reading ? 'Read '.$time(\App\Services\Network\RouterHealth::readAt($reading)) : 'CPU, memory and uptime appear once the router is online.' }}">
        @if ($health['error'])
            <x-ui.alert-banner tone="warning" class="mb-4">{{ $health['error'] }}</x-ui.alert-banner>
        @endif

        <dl class="grid gap-4 text-sm sm:grid-cols-3">
            <div>
                <dt class="text-slate-500">CPU</dt>
                <dd class="mt-1 text-lg font-bold">{{ isset($reading['cpu']) ? $reading['cpu'].'%' : '—' }}</dd>
                @isset($reading['cpu'])
                    <x-ui.progress-bar :value="$reading['cpu']" class="mt-2" />
                @endisset
            </div>
            <div>
                <dt class="text-slate-500">Memory</dt>
                <dd class="mt-1 text-lg font-bold">{{ isset($reading['memory_percent']) ? $reading['memory_percent'].'%' : '—' }}</dd>
                @isset($reading['memory_percent'])
                    <x-ui.progress-bar :value="$reading['memory_percent']" class="mt-2" />
                    <p class="mt-1 text-xs text-slate-500">{{ $megabytes($reading['memory_used']) }} of {{ $megabytes($reading['memory_total']) }}</p>
                @endisset
            </div>
            <div>
                <dt class="text-slate-500">Uptime</dt>
                <dd class="mt-1 text-lg font-bold">{{ isset($reading['uptime']) ? \App\Services\Network\RouterHealth::duration($reading['uptime']) : '—' }}</dd>
            </div>
        </dl>
    </x-ui.card>

    <x-ui.card title="Operations" x-data="{ confirming: false }">
        <div class="flex flex-wrap items-center gap-3">
            @if ($downloaded)
                <a href="{{ route('routers.logs', $router) }}" class="macho-secondary-action">View log</a>
            @endif

            @can('routers.operate')
                @if ($managed && $online && $downloaded)
                    <form method="POST" action="{{ route('routers.sync-time', $router) }}">
                        @csrf
                        <button type="submit" class="macho-secondary-action">Sync time</button>
                    </form>
                    <button type="button" x-show="!confirming" @click="confirming = true" class="rounded-md border border-red-300 bg-white px-4 py-2 text-sm font-semibold text-red-700 hover:bg-red-50">Reboot router</button>
                @endif
            @endcan
        </div>

        @can('routers.operate')
            @if ($managed && $online && $downloaded)
                <form method="POST" action="{{ route('routers.reboot', $router) }}" x-show="confirming" style="display: none;" class="mt-4 flex flex-wrap items-center gap-3">
                    @csrf
                    <span class="text-sm font-semibold text-red-800">Subscribers on this router will lose service while it restarts.</span>
                    <button type="submit" class="rounded-md bg-red-700 px-4 py-2 text-sm font-semibold text-white hover:bg-red-800">Yes, reboot</button>
                    <button type="button" @click="confirming = false" class="macho-secondary-action">Cancel</button>
                </form>
                <p class="mt-4 text-xs text-slate-500">Sync time sets the router clock and time zone to {{ $timezone }} and turns on NTP.</p>
            @else
                <p class="mt-4 text-sm text-slate-500">{{ $managed ? 'Reboot and time sync are available once the router is online.' : 'Switch this router to managed mode to reboot it or sync its time.' }}</p>
            @endif
        @endcan

        @if (! $downloaded)
            <p class="mt-4 text-sm text-slate-500">Operations are available after the setup command has run.</p>
        @endif
    </x-ui.card>
</div>
