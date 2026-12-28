@use('App\Services\Operations\EquipmentInventory')
@use('App\Services\Operations\OperationsWorkspace')
@php
    $select = 'mt-1 block w-full text-sm';
    $active = array_filter($filters, fn ($value) => filled($value));
    $filtered = $active !== [];
    $createUrl = route('equipment.create', $subscriber && ! $subscriber->trashed() ? ['subscriber_id' => $subscriber->id] : []);
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Operations</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Equipment</h2>
                <p class="mt-2 text-sm">Track stock, customer devices and returns.</p>
            </div>
            <div class="macho-page-actions">
                @if ($accessPointsUrl)
                    <a href="{{ $accessPointsUrl }}" class="macho-dark-action" data-access-points-link>Access points</a>
                @endif
                <a href="{{ route('equipment.recovery') }}" class="macho-dark-action">To recover</a>
                @can('equipment.manage')
                    <a href="{{ $createUrl }}" class="macho-primary-action">Add equipment</a>
                @endcan
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('operations.partials.flash')

            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <x-ui.stat-card label="In stock" :value="number_format($counts['in_stock'] ?? 0)" :hint="number_format($counts['returned'] ?? 0).' more returned'" :href="route('equipment.index', ['status' => 'in_stock'])" />
                <x-ui.stat-card label="Assigned" :value="number_format($counts['assigned'] ?? 0)" hint="With subscribers" :href="route('equipment.index', ['status' => 'assigned'])" />
                <x-ui.stat-card label="Damaged" :value="number_format($counts['damaged'] ?? 0)" hint="Needs repair or replacement" :href="route('equipment.index', ['status' => 'damaged'])" />
                <x-ui.stat-card label="To recover" :value="number_format($recoveryCount)" hint="Expired, blocked or deleted subscribers" :href="route('equipment.recovery')" />
            </div>

            <x-ui.card>
                <form method="GET" action="{{ route('equipment.index') }}" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4 lg:items-end">
                    @if ($subscriber)
                        <input type="hidden" name="subscriber_id" value="{{ $subscriber->id }}">
                        <p class="text-sm text-slate-700 sm:col-span-2 lg:col-span-4">Showing equipment held by <strong>{{ $subscriber->name }}</strong> ({{ $subscriber->account_number }}{{ $subscriber->trashed() ? ', deleted' : '' }}).</p>
                    @endif
                    <div class="sm:col-span-2">
                        <x-input-label for="q" value="Search" />
                        <x-text-input id="q" name="q" type="search" class="mt-1 block w-full text-sm" :value="$filters['q'] ?? ''" placeholder="Name, model, serial number, MAC or supplier" />
                    </div>
                    <div>
                        <x-input-label for="type" value="Type" />
                        <select id="type" name="type" class="{{ $select }}">
                            <option value="">All types</option>
                            @foreach ($types as $key => $label)
                                <option value="{{ $key }}" @selected(($filters['type'] ?? '') === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="status" value="Status" />
                        <select id="status" name="status" class="{{ $select }}">
                            <option value="">All statuses</option>
                            @foreach ($statuses as $option)
                                <option value="{{ $option->value }}" @selected(($filters['status'] ?? '') === $option->value)>{{ EquipmentInventory::statusLabel($option) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="site_id" value="Site" />
                        <select id="site_id" name="site_id" class="{{ $select }}">
                            <option value="">All sites</option>
                            @foreach ($sites as $site)
                                <option value="{{ $site->id }}" @selected((string) ($filters['site_id'] ?? '') === (string) $site->id)>{{ $site->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="warranty" value="Warranty" />
                        <select id="warranty" name="warranty" class="{{ $select }}">
                            <option value="">Any</option>
                            <option value="active" @selected(($filters['warranty'] ?? '') === 'active')>Under warranty</option>
                            <option value="expiring" @selected(($filters['warranty'] ?? '') === 'expiring')>Ending soon</option>
                            <option value="expired" @selected(($filters['warranty'] ?? '') === 'expired')>Ended</option>
                        </select>
                    </div>
                    <div class="flex items-center gap-4 sm:col-span-2">
                        <x-primary-button>Apply filters</x-primary-button>
                        @if ($filtered)
                            <a href="{{ route('equipment.index') }}" class="macho-inline-link text-sm">Clear</a>
                        @endif
                    </div>
                </form>
            </x-ui.card>

            <x-ui.table-shell :title="number_format($items->total()).' '.\Illuminate\Support\Str::plural('item', $items->total())">
                @if ($items->isEmpty())
                    @if ($filtered)
                        <x-ui.empty-state label="Equipment" title="No matching equipment" message="Try a different search or clear the filters." action="Clear filters" :href="route('equipment.index')" />
                    @elseif (auth()->user()->can('equipment.manage'))
                        <x-ui.empty-state label="Equipment" title="No equipment yet" message="Add routers, CPEs and other devices to follow where each one is." action="Add equipment" :href="$createUrl" />
                    @else
                        <x-ui.empty-state label="Equipment" title="No equipment yet" message="Devices in the inventory will appear here." />
                    @endif
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>Equipment</th>
                                    <th>Serial / MAC</th>
                                    <th>Status</th>
                                    <th>Subscriber</th>
                                    <th>Warranty</th>
                                    <th class="text-right">Price</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($items as $item)
                                    <tr>
                                        <td data-label="Equipment">
                                            <a href="{{ route('equipment.show', $item) }}" class="macho-inline-link">{{ $item->name }}</a>
                                            <div class="text-xs text-slate-500">{{ OperationsWorkspace::label('equipment.types', $item->type) }}{{ $item->model ? ' · '.$item->model : '' }}</div>
                                        </td>
                                        <td data-label="Serial / MAC">
                                            <div>{{ $item->serial_number ?? '—' }}</div>
                                            @if ($item->mac_address)
                                                <div class="macho-id text-slate-500">{{ $item->mac_address }}</div>
                                            @endif
                                        </td>
                                        <td data-label="Status">
                                            @include('operations.equipment.status')
                                            @if ($reason = $item->recoveryReason())
                                                <div class="mt-1 text-xs font-semibold text-red-700">Recover · {{ strtolower($reason) }}</div>
                                            @endif
                                        </td>
                                        <td data-label="Subscriber">@include('operations.equipment.holder', ['holder' => $item->subscriber])</td>
                                        <td data-label="Warranty" class="whitespace-nowrap">
                                            @if ($item->warranty_ends_on)
                                                <span @class(['text-slate-400' => $item->warranty_ends_on->toDateString() < $today])>{{ $item->warranty_ends_on->format('j M Y') }}</span>
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td data-label="Price" class="whitespace-nowrap text-right">
                                            {{ $item->price()->format() }}
                                            @unless ($item->balance()->isZero())
                                                <div class="text-xs text-amber-700">{{ $item->balance()->format() }} unpaid</div>
                                            @endunless
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-ui.pagination :items="$items" />
                @endif
            </x-ui.table-shell>
        </div>
    </div>
</x-app-layout>
