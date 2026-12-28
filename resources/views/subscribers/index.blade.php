@php
    $typeLabel = fn ($type) => match ($type) { \App\Enums\SubscriberType::Pppoe => 'PPPoE', \App\Enums\SubscriberType::Binding => 'IP/MAC binding', default => ucfirst($type->value) };
    $select = 'mt-1 block w-full text-sm';
    $filtered = collect($filters)->filter(fn ($value) => filled($value))->isNotEmpty();
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Customers</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Subscribers</h2>
                <p class="mt-2 text-sm">Find PPPoE, Hotspot and binding customers and check their service.</p>
            </div>

            <div class="macho-page-actions">
                @if (\Illuminate\Support\Facades\Route::has('imports.create') && auth()->user()->can('subscribers.import'))
                    <a href="{{ route('imports.create') }}" class="macho-dark-action">Import</a>
                @endif
                @if (\Illuminate\Support\Facades\Route::has('exports.subscribers') && auth()->user()->can('subscribers.export'))
                    <a href="{{ route('exports.subscribers', array_filter($filters, fn ($value) => filled($value))) }}" class="macho-dark-action">Export CSV</a>
                @endif
                @can('subscribers.create')
                    <a href="{{ route('subscribers.create') }}" class="macho-primary-action">Add subscriber</a>
                @endcan
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('success'))
                <x-ui.alert-banner>{{ session('success') }}</x-ui.alert-banner>
            @endif

            @if ($errors->any())
                <x-ui.alert-banner tone="danger">{{ $errors->first() }}</x-ui.alert-banner>
            @endif

            <x-ui.card>
                <form method="GET" action="{{ route('subscribers.index') }}" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-6 lg:items-end">
                    <div class="sm:col-span-2">
                        <x-input-label for="q" value="Search" />
                        <x-text-input id="q" name="q" type="search" class="mt-1 block w-full text-sm" :value="$filters['q'] ?? ''" placeholder="Name, username, account, phone, email, IP or MAC" />
                    </div>
                    <div>
                        <x-input-label for="type" value="Type" />
                        <select id="type" name="type" class="{{ $select }}">
                            <option value="">All types</option>
                            @foreach ($types as $type)
                                <option value="{{ $type->value }}" @selected(($filters['type'] ?? '') === $type->value)>{{ $typeLabel($type) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="status" value="Status" />
                        <select id="status" name="status" class="{{ $select }}">
                            <option value="">All statuses</option>
                            @foreach ($statuses as $status)
                                <option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ ucfirst($status->value) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="package_id" value="Package" />
                        <select id="package_id" name="package_id" class="{{ $select }}">
                            <option value="">All packages</option>
                            @foreach ($packages as $package)
                                <option value="{{ $package->id }}" @selected((string) ($filters['package_id'] ?? '') === (string) $package->id)>{{ $package->name }}{{ $package->trashed() ? ' (archived)' : '' }}</option>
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
                    <div class="flex items-center gap-4 sm:col-span-2 lg:col-span-6">
                        <x-primary-button>Apply filters</x-primary-button>
                        @if ($filtered)
                            <a href="{{ route('subscribers.index') }}" class="macho-inline-link text-sm">Clear</a>
                        @endif
                    </div>
                </form>
            </x-ui.card>

            <x-ui.table-shell :title="$subscribers->total().' '.\Illuminate\Support\Str::plural('subscriber', $subscribers->total())" :subtitle="'Times shown in '.$timezone">
                @if ($subscribers->isEmpty())
                    @if ($filtered)
                        <x-ui.empty-state label="Subscribers" title="No matching subscribers" message="Try a different search or clear the filters." action="Clear filters" :href="route('subscribers.index')" />
                    @elseif (auth()->user()->can('subscribers.create'))
                        <x-ui.empty-state label="Subscribers" title="No subscribers yet" message="Add your first PPPoE, Hotspot or binding customer." action="Add subscriber" :href="route('subscribers.create')" />
                    @else
                        <x-ui.empty-state label="Subscribers" title="No subscribers yet" message="Subscribers added by your team will appear here." />
                    @endif
                @else
                    <div class="macho-table">
                        <table class="w-full" style="min-width: 52rem">
                            <thead>
                                <tr>
                                    <th>Subscriber</th>
                                    <th>Account</th>
                                    <th>Type</th>
                                    <th>Package</th>
                                    <th>Router</th>
                                    <th>Status</th>
                                    <th>Expires</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($subscribers as $subscriber)
                                    <tr>
                                        <td class="min-w-48">
                                            <a href="{{ route('subscribers.show', $subscriber) }}" class="macho-inline-link">{{ $subscriber->name }}</a>
                                            <div class="text-xs text-slate-500">{{ $subscriber->username }}@if ($subscriber->phone) · <span class="whitespace-nowrap">{{ $subscriber->phone }}</span>@endif</div>
                                        </td>
                                        <td class="whitespace-nowrap"><span class="font-mono text-xs">{{ $subscriber->account_number }}</span></td>
                                        <td class="whitespace-nowrap">{{ $typeLabel($subscriber->type) }}</td>
                                        <td>{{ $subscriber->package ? $subscriber->package->name.($subscriber->package->trashed() ? ' (archived)' : '') : '—' }}</td>
                                        <td>{{ $subscriber->router?->name ?? '—' }}</td>
                                        <td class="whitespace-nowrap">@include('subscribers.partials.status')</td>
                                        <td class="whitespace-nowrap">{{ $subscriber->expires_at?->setTimezone($timezone)->format('j M Y, H:i') ?? 'No expiry' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-ui.pagination :items="$subscribers" />
                @endif
            </x-ui.table-shell>
        </div>
    </div>
</x-app-layout>
