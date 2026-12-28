@php
    $compensated = $run->result['compensated'] ?? [];
    $skipped = $run->result['skipped'] ?? [];
@endphp

<x-app-layout>
    <x-slot name="header">
        @include('network.partials.header', [
            'eyebrow' => 'Outage compensation',
            'title' => 'Compensation run',
            'subtitle' => $router->name.' · '.$run->created_at->copy()->setTimezone($timezone)->format('j M Y, H:i'),
            'back' => route('routers.show', $router),
            'backLabel' => 'Back to router',
        ])
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
            @include('network.partials.flash')

            <div class="grid gap-4 sm:grid-cols-3">
                <x-ui.stat-card label="Compensated" :value="count($compensated)" icon="team" />
                <x-ui.stat-card label="Minutes each" :value="$run->payload['minutes'] ?? 0" icon="health" />
                <x-ui.stat-card label="Skipped" :value="count($skipped)" icon="fault" />
            </div>

            <x-ui.table-shell title="Subscribers" subtitle="{{ ($run->payload['note'] ?? '').($run->user ? ' · by '.$run->user->name : '') }}">
                <div class="macho-table macho-table-stacked">
                    <table class="w-full text-sm">
                        <thead>
                            <tr>
                                <th>Subscriber</th>
                                <th>Result</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($run->payload['subscriber_ids'] ?? [] as $id)
                                @php $subscriber = $subscribers->get($id); @endphp
                                <tr>
                                    <td data-label="Subscriber">
                                        <span class="font-semibold text-slate-900">{{ $subscriber?->name ?? 'Removed subscriber' }}</span>
                                        @if ($subscriber)
                                            <span class="block text-xs text-slate-500">{{ $subscriber->account_number }}</span>
                                        @endif
                                    </td>
                                    <td data-label="Result">
                                        @if (isset($compensated[$id]))
                                            <x-ui.status-badge status="success">Compensated</x-ui.status-badge>
                                        @elseif (isset($skipped[$id]))
                                            <x-ui.status-badge status="warning">{{ $skipped[$id] }}</x-ui.status-badge>
                                        @else
                                            <x-ui.status-badge status="pending">Not applied</x-ui.status-badge>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-ui.table-shell>
        </div>
    </div>
</x-app-layout>
