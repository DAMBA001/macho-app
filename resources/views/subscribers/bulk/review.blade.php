@php
    $time = fn ($date) => $date?->setTimezone($timezone)->format('j M Y, H:i') ?? 'No expiry';
    $eligible = $rows->whereNull('problem');
    $skipped = $rows->whereNotNull('problem');
    $duration = $preview['amount'].' '.\Illuminate\Support\Str::plural(\Illuminate\Support\Str::singular($preview['unit']), $preview['amount']);
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Subscribers</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Review compensation</h2>
                <p class="mt-2 text-sm">Check the new expiry times before applying this compensation.</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('subscribers.bulk.compensation.edit', $draft['run']) }}" class="macho-dark-action">Change details</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('error'))
                <x-ui.alert-banner tone="danger">{{ session('error') }}</x-ui.alert-banner>
            @endif
            @if ($errors->any())
                <x-ui.alert-banner tone="danger">{{ $errors->first() }}</x-ui.alert-banner>
            @endif

            <div class="grid gap-4 sm:grid-cols-3">
                <x-ui.stat-card label="Subscribers to compensate" :value="$eligible->count()" />
                <x-ui.stat-card label="Time each" :value="$duration" />
                <x-ui.stat-card label="Skipped" :value="$skipped->count() + $missing" />
            </div>

            <x-ui.table-shell title="Who will be compensated" :subtitle="'Reason: '.$preview['note'].' · Times shown in '.$timezone">
                @if ($eligible->isEmpty())
                    <x-ui.empty-state label="Compensation" title="Nobody to compensate" message="None of the selected subscribers can be compensated any more." action="Back to subscribers" :href="route('subscribers.index')" />
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full">
                            <thead><tr><th>Subscriber</th><th>Package</th><th>Status</th><th>Current expiry</th><th>New expiry</th></tr></thead>
                            <tbody>
                                @foreach ($eligible as $row)
                                    @php $subscriber = $row['subscriber']; @endphp
                                    <tr>
                                        <td data-label="Subscriber">
                                            <span class="font-bold text-slate-900">{{ $subscriber->name }}</span>
                                            <div class="font-mono text-xs text-slate-500">{{ $subscriber->account_number }}</div>
                                        </td>
                                        <td data-label="Package">{{ $subscriber->package?->name ?? '—' }}</td>
                                        <td data-label="Status">@include('subscribers.partials.status')</td>
                                        <td data-label="Current expiry" class="whitespace-nowrap">{{ $time($subscriber->expires_at) }}</td>
                                        <td data-label="New expiry" class="whitespace-nowrap font-bold text-slate-950">{{ $time($row['next']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <p class="mt-4 text-sm text-slate-500">Expired subscribers start from the time you apply this compensation.</p>

                    <form method="POST" action="{{ route('subscribers.bulk.compensation.apply', $draft['run']) }}" class="mt-4 flex flex-wrap items-center gap-3"
                          x-data="{ sending: false }" @submit="if (sending) { $event.preventDefault() } sending = true" @pageshow.window="sending = false">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $preview['revision'] }}">
                        <x-primary-button x-bind:disabled="sending" class="disabled:opacity-50">Apply compensation</x-primary-button>
                        <a href="{{ route('subscribers.index') }}" class="macho-inline-link text-sm">Cancel</a>
                    </form>
                @endif
            </x-ui.table-shell>

            @if ($skipped->isNotEmpty() || $missing > 0)
                <x-ui.table-shell title="Skipped subscribers">
                    <ul class="divide-y divide-slate-100 text-sm">
                        @foreach ($skipped as $row)
                            <li class="flex flex-wrap items-center gap-3 py-2">
                                <span class="font-bold text-slate-900">{{ $row['subscriber']->name }}</span>
                                <x-ui.status-badge status="warning">{{ $row['problem'] }}</x-ui.status-badge>
                            </li>
                        @endforeach
                        @if ($missing > 0)
                            <li class="py-2 text-slate-500">{{ $missing }} {{ \Illuminate\Support\Str::plural('subscriber', $missing) }} no longer available.</li>
                        @endif
                    </ul>
                </x-ui.table-shell>
            @endif
        </div>
    </div>
</x-app-layout>
