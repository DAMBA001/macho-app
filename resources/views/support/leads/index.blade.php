@php
    $when = fn ($date) => $date?->setTimezone($timezone)->format('j M Y, H:i');
    $count = fn (int $n) => number_format($n).' '.\Illuminate\Support\Str::plural('lead', $n);
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Sales</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Leads</h2>
                <p class="mt-2 text-sm">Track prospective customers.</p>
            </div>
            <div class="macho-page-actions">
                @can('leads.manage')
                    <a href="{{ route('leads.create') }}" class="macho-primary-action">New lead</a>
                @endcan
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('support.partials.flash')

            <x-ui.table-shell :title="$count($leads->total())" :subtitle="'Times shown in '.$timezone">
                @if ($leads->isEmpty())
                    @can('leads.manage')
                        <x-ui.empty-state label="Leads" title="No leads yet" message="Add a prospective customer to start following up." action="New lead" :href="route('leads.create')" />
                    @else
                        <x-ui.empty-state label="Leads" title="No leads yet" message="Prospective customers will appear here." />
                    @endcan
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>Lead</th>
                                    <th>Stage</th>
                                    <th>Owner</th>
                                    <th>Source</th>
                                    <th>Next action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($leads as $lead)
                                    <tr>
                                        <td data-label="Lead">
                                            <a href="{{ route('leads.show', $lead) }}" class="macho-inline-link break-words">{{ $lead->name }}</a>
                                            <div class="text-xs text-slate-500">{{ $lead->phone }}</div>
                                        </td>
                                        <td data-label="Stage">
                                            @include('support.partials.stage')
                                            @if ($lead->subscriber)
                                                <div class="mt-1 text-xs text-slate-500">{{ $lead->subscriber->account_number }}{{ $lead->subscriber->trashed() ? ' (deleted)' : '' }}</div>
                                            @endif
                                        </td>
                                        <td data-label="Owner">{{ $lead->assignee?->name ?? 'Unassigned' }}</td>
                                        <td data-label="Source">{{ $lead->source ?: '—' }}</td>
                                        <td data-label="Next action">
                                            @if ($lead->isConverted())
                                                <span class="text-slate-500">Converted {{ $when($lead->converted_at) }}</span>
                                            @elseif ($lead->next_action || $lead->next_action_at)
                                                <div class="break-words">{{ $lead->next_action ?: 'Follow up' }}</div>
                                                @if ($lead->next_action_at)
                                                    <div @class(['text-xs', 'font-bold text-red-700' => $lead->isNextActionOverdue(), 'text-slate-500' => ! $lead->isNextActionOverdue()])>
                                                        {{ $when($lead->next_action_at) }}{{ $lead->isNextActionOverdue() ? ' · overdue' : '' }}
                                                    </div>
                                                @endif
                                            @else
                                                —
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-ui.pagination :items="$leads" />
                @endif
            </x-ui.table-shell>
        </div>
    </div>
</x-app-layout>
