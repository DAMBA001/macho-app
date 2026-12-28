@php
    $time = fn ($value) => $value ? $value->copy()->setTimezone($timezone)->format('j M Y, H:i') : 'None';
    $eligible = $rows->whereNull('problem');
    $skipped = $rows->whereNotNull('problem');
@endphp

<x-app-layout>
    <x-slot name="header">
        @include('network.partials.header', [
            'eyebrow' => 'Outage compensation',
            'title' => 'Review compensation',
            'subtitle' => $router->name,
            'back' => route('routers.compensation.create', $router),
            'backLabel' => 'Change selection',
        ])
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
            @include('network.partials.flash')

            <div class="grid gap-4 sm:grid-cols-3">
                <x-ui.stat-card label="Subscribers to compensate" :value="$eligible->count()" icon="team" />
                <x-ui.stat-card label="Minutes each" :value="$preview['minutes']" icon="health" />
                <x-ui.stat-card label="Skipped" :value="$skipped->count()" icon="fault" />
            </div>

            <x-ui.table-shell title="Who will be compensated" subtitle="Reason: {{ $preview['note'] }}">
                @if ($eligible->isEmpty())
                    <x-ui.empty-state label="Compensation" title="Nobody to compensate" message="None of the selected subscribers can be compensated any more." />
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full text-sm">
                            <thead>
                                <tr>
                                    <th>Subscriber</th>
                                    <th>Package</th>
                                    <th>Current expiry</th>
                                    <th>New expiry</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($eligible as $row)
                                    <tr>
                                        <td data-label="Subscriber">
                                            <span class="font-semibold text-slate-900">{{ $row['subscriber']->name }}</span>
                                            <span class="block text-xs text-slate-500">{{ $row['subscriber']->account_number }}</span>
                                        </td>
                                        <td data-label="Package">{{ $row['subscriber']->package?->name ?? '—' }}</td>
                                        <td data-label="Current expiry">{{ $time($row['subscriber']->expires_at) }}</td>
                                        <td data-label="New expiry" class="font-semibold">{{ $time($row['next']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <form method="POST" action="{{ route('routers.compensation.apply', [$router, $preview['token']]) }}" class="mt-5" x-data="{ sending: false }" @submit="if (sending) { $event.preventDefault() } sending = true">
                        @csrf
                        <x-primary-button x-bind:disabled="sending">Apply compensation</x-primary-button>
                    </form>
                @endif
            </x-ui.table-shell>

            @if ($skipped->isNotEmpty())
                <x-ui.table-shell title="Skipped subscribers">
                    <ul class="divide-y divide-slate-100 text-sm">
                        @foreach ($skipped as $row)
                            <li class="flex flex-wrap items-center gap-3 py-2">
                                <span class="font-semibold">{{ $row['subscriber']->name }}</span>
                                <x-ui.status-badge status="warning">{{ $row['problem'] }}</x-ui.status-badge>
                            </li>
                        @endforeach
                    </ul>
                </x-ui.table-shell>
            @endif
        </div>
    </div>
</x-app-layout>
