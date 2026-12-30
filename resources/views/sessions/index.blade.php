@php
    $format = \App\Services\Sessions\SessionFormat::class;
    $select = 'mt-1 block w-full text-sm';
    $filtered = collect($filters)->except(['state', 'reason'])->isNotEmpty() || $state !== 'online';
    $time = fn ($value) => $value?->setTimezone($timezone)->format('j M Y, H:i') ?? '—';
    $canViewSubscribers = auth()->user()->can('subscribers.view');
    $canManage = auth()->user()->can('sessions.manage');
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Network</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Sessions</h2>
                <p class="mt-2 text-sm">See who is online right now and why logins were refused.</p>
            </div>

            <div class="macho-page-actions">
                @if (\Illuminate\Support\Facades\Route::has('exports.sessions') && auth()->user()->can('reports.view'))
                    <a href="{{ route('exports.sessions', \Illuminate\Support\Arr::only($filters, ['q', 'type', 'mikrotik_device_id', 'subscriber_id'])) }}" class="macho-dark-action" title="Export the last {{ (int) config('exchange.sessions.default_days', 30) }} days of sessions">Export CSV</a>
                @endif
                <a href="{{ request()->fullUrl() }}" class="macho-dark-action">Refresh</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('success'))
                <x-ui.alert-banner tone="success" role="status">{{ session('success') }}</x-ui.alert-banner>
            @endif

            @if (session('error'))
                <x-ui.alert-banner tone="danger" role="alert">{{ session('error') }}</x-ui.alert-banner>
            @endif

            @if ($errors->any())
                <x-ui.alert-banner tone="danger" role="alert">{{ $errors->first() }}</x-ui.alert-banner>
            @endif

            @if ($simulated)
                <x-ui.alert-banner tone="warning">Simulated disconnects are on. Disconnecting a session here does not contact a router.</x-ui.alert-banner>
            @endif

            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.stat-card label="Online now" :value="number_format($onlineCount)" hint="Across every router" />
                <x-ui.stat-card label="Refused logins" :value="number_format($refusalCount)" :hint="'In the last '.$refusalHours.' hours'" />
            </div>

            <x-ui.card>
                <form method="GET" action="{{ route('sessions.index') }}" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5 lg:items-end">
                    @if ($subscriber)
                        <input type="hidden" name="subscriber_id" value="{{ $subscriber->id }}">
                        <p class="text-sm text-slate-600 sm:col-span-2 lg:col-span-5">
                            Showing sessions for <span class="font-bold text-slate-950">{{ $subscriber->name }}</span>.
                            <a href="{{ route('sessions.index', collect($filters)->except('subscriber_id')->all()) }}" class="macho-inline-link">Show everyone</a>
                        </p>
                    @endif
                    <div class="sm:col-span-2">
                        <x-input-label for="q" value="Search" />
                        <x-text-input id="q" name="q" type="search" class="mt-1 block w-full text-sm" :value="$filters['q'] ?? ''" placeholder="Name, username, account, IP or MAC" />
                    </div>
                    <div>
                        <x-input-label for="state" value="Sessions" />
                        <select id="state" name="state" class="{{ $select }}">
                            <option value="online" @selected($state === 'online')>Online</option>
                            <option value="ended" @selected($state === 'ended')>Ended</option>
                            <option value="all" @selected($state === 'all')>All</option>
                        </select>
                    </div>
                    <div>
                        <x-input-label for="type" value="Type" />
                        <select id="type" name="type" class="{{ $select }}">
                            <option value="">All types</option>
                            @foreach ($types as $type)
                                <option value="{{ $type->value }}" @selected(($filters['type'] ?? '') === $type->value)>{{ $format::type($type) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="mikrotik_device_id" value="Router" />
                        <select id="mikrotik_device_id" name="mikrotik_device_id" class="{{ $select }}">
                            <option value="">All routers</option>
                            @foreach ($routers as $router)
                                <option value="{{ $router->id }}" @selected((string) ($filters['mikrotik_device_id'] ?? '') === (string) $router->id)>{{ $router->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="lg:col-span-2">
                        <x-input-label for="reason" value="Refusal reason (refused logins only)" />
                        <select id="reason" name="reason" class="{{ $select }}">
                            <option value="">All reasons</option>
                            @foreach ($reasons as $reason)
                                <option value="{{ $reason->value }}" @selected(($filters['reason'] ?? '') === $reason->value)>{{ $format::reason($reason->value) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="flex items-center gap-4 sm:col-span-2 lg:col-span-3">
                        <x-primary-button>Apply filters</x-primary-button>
                        @if ($filtered || isset($filters['reason']))
                            <a href="{{ route('sessions.index') }}" class="macho-inline-link text-sm">Clear</a>
                        @endif
                    </div>
                </form>
            </x-ui.card>

            <x-ui.table-shell
                :title="$sessions->total().' '.($state === 'all' ? '' : $state.' ').\Illuminate\Support\Str::plural('session', $sessions->total())"
                :subtitle="'Times shown in '.$timezone"
            >
                @if ($sessions->isEmpty())
                    @if ($filtered)
                        <x-ui.empty-state label="Sessions" title="No matching sessions" message="Try a different search or clear the filters." action="Clear filters" :href="route('sessions.index')" />
                    @else
                        <x-ui.empty-state label="Sessions" title="Nobody is online" message="Subscribers appear here when they connect through one of your routers." />
                    @endif
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>Subscriber</th>
                                    <th>Connection</th>
                                    <th>Address</th>
                                    <th>Started</th>
                                    <th>Usage</th>
                                    <th>Status</th>
                                    @if ($canManage)
                                        <th class="text-right">Action</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($sessions as $session)
                                    @php $owner = $session->subscriber; @endphp
                                    <tr>
                                        <td class="min-w-44" data-label="Subscriber">
                                            @if ($owner && $canViewSubscribers && ! $owner->trashed())
                                                <a href="{{ route('subscribers.show', $owner) }}" class="macho-inline-link">{{ $owner->name }}</a>
                                            @else
                                                <span class="font-bold text-slate-950">{{ $owner?->name ?? $session->username }}</span>
                                            @endif
                                            <div class="text-xs text-slate-500">{{ $session->username }}@if ($owner) · {{ $format::type($owner->type) }}@endif</div>
                                        </td>
                                        <td data-label="Connection">
                                            {{ $session->router?->name ?? '—' }}
                                            <div class="text-xs text-slate-500">{{ $owner?->package ? $owner->package->name.($owner->package->trashed() ? ' (archived)' : '') : '—' }}</div>
                                        </td>
                                        <td data-label="Address">
                                            <span class="macho-id">{{ $session->framed_ip ?? '—' }}</span>
                                            @if ($session->mac_address)
                                                <div class="macho-id text-slate-500">{{ $session->mac_address }}</div>
                                            @endif
                                        </td>
                                        <td class="whitespace-nowrap" data-label="Started">
                                            {{ $time($session->started_at) }}
                                            <div class="text-xs text-slate-500">{{ $format::duration($session->started_at, $session->stopped_at) }}</div>
                                        </td>
                                        <td class="whitespace-nowrap" data-label="Usage">
                                            <div>↓ {{ $format::bytes($session->download_bytes) }}</div>
                                            <div class="text-xs text-slate-500">↑ {{ $format::bytes($session->upload_bytes) }}</div>
                                        </td>
                                        <td class="whitespace-nowrap" data-label="Status">
                                            @if ($session->stopped_at === null)
                                                <x-ui.status-badge status="online" />
                                            @else
                                                <x-ui.status-badge status="ended" />
                                                <div class="mt-1 text-xs text-slate-500">{{ $time($session->stopped_at) }}</div>
                                            @endif
                                        </td>
                                        @if ($canManage)
                                            <td class="whitespace-nowrap xl:text-right" data-label="Action">
                                                @if ($session->stopped_at === null)
                                                    <div x-data="{ confirming: false }" class="flex items-center justify-start gap-2 xl:justify-end">
                                                        <button type="button" x-show="!confirming" @click="confirming = true" class="macho-secondary-action !px-3 !py-1.5" aria-label="Disconnect {{ $session->username }}">Disconnect</button>
                                                        <form method="POST" action="{{ route('sessions.disconnect', $session) }}" x-show="confirming" x-cloak class="flex items-center gap-2">
                                                            @csrf
                                                            @foreach ($filters as $name => $value)
                                                                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                                                            @endforeach
                                                            @if ($sessions->currentPage() > 1)
                                                                <input type="hidden" name="page" value="{{ $sessions->currentPage() }}">
                                                            @endif
                                                            <button type="submit" class="macho-danger-action !px-3 !py-1.5">Confirm</button>
                                                            <button type="button" @click="confirming = false" class="macho-inline-link whitespace-nowrap text-sm">Cancel</button>
                                                        </form>
                                                    </div>
                                                @endif
                                            </td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-ui.pagination :items="$sessions" />
                @endif
            </x-ui.table-shell>

            <x-ui.table-shell title="Recent refused logins" :subtitle="'The latest refusals from the last '.$refusalHours.' hours'">
                @if ($refusals->isEmpty())
                    <x-ui.empty-state label="Refused logins" title="No refused logins" message="Logins your routers turn away will be listed here with the reason." />
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>When</th>
                                    <th>Username</th>
                                    <th>Reason</th>
                                    <th>Router</th>
                                    <th>MAC address</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($refusals as $attempt)
                                    <tr>
                                        <td class="whitespace-nowrap" data-label="When">{{ $time($attempt->created_at) }}</td>
                                        <td data-label="Username">
                                            @if ($attempt->subscriber && $canViewSubscribers && ! $attempt->subscriber->trashed())
                                                <a href="{{ route('subscribers.show', $attempt->subscriber) }}" class="macho-inline-link">{{ $attempt->username }}</a>
                                                <div class="text-xs text-slate-500">{{ $attempt->subscriber->name }}</div>
                                            @else
                                                <span class="font-bold text-slate-950">{{ $attempt->username }}</span>
                                            @endif
                                        </td>
                                        <td data-label="Reason"><x-ui.status-badge status="failed">{{ $format::reason($attempt->reason) }}</x-ui.status-badge></td>
                                        <td data-label="Router">{{ $attempt->router?->name ?? '—' }}</td>
                                        <td data-label="MAC address"><span class="macho-id">{{ $attempt->mac_address ?? '—' }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-ui.table-shell>
        </div>
    </div>
</x-app-layout>
