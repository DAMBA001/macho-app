@php
    $select = 'mt-1 block w-full text-sm';
    $format = \App\Services\Audit\AuditEntryPresenter::class;
    $query = $filters + ($entries->currentPage() > 1 ? ['page' => $entries->currentPage()] : []);
@endphp

<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title">Workspace</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Audit log</h2>
            <p class="mt-2 text-sm">See who changed what in this workspace.</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if ($errors->any())
                <x-ui.alert-banner tone="danger">{{ $errors->first() }}</x-ui.alert-banner>
            @endif

            <x-ui.card>
                <form method="GET" action="{{ route('audit.index') }}" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 lg:items-end">
                    <div>
                        <x-input-label for="action" value="Action" />
                        <select id="action" name="action" class="{{ $select }}">
                            <option value="">All actions</option>
                            @foreach ($actions as $value => $label)
                                <option value="{{ $value }}" @selected(($filters['action'] ?? '') === (string) $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="record_type" value="Record type" />
                        <select id="record_type" name="record_type" class="{{ $select }}">
                            <option value="">All record types</option>
                            @foreach ($recordTypes as $value => $label)
                                <option value="{{ $value }}" @selected(($filters['record_type'] ?? '') === (string) $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="user_id" value="Operator" />
                        <select id="user_id" name="user_id" class="{{ $select }}">
                            <option value="">All operators</option>
                            @foreach ($operators as $operator)
                                <option value="{{ $operator->id }}" @selected((string) ($filters['user_id'] ?? '') === (string) $operator->id)>{{ $operator->name }}{{ $operator->is_active === false ? ' (inactive)' : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="source" value="Source" />
                        <select id="source" name="source" class="{{ $select }}">
                            <option value="">All sources</option>
                            @foreach ($sources as $source)
                                <option value="{{ $source->value }}" @selected(($filters['source'] ?? '') === $source->value)>{{ $format::source($source) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="from" value="From" />
                        <x-text-input id="from" name="from" type="date" class="mt-1 block w-full text-sm" :value="$filters['from'] ?? ''" />
                    </div>
                    <div>
                        <x-input-label for="to" value="To" />
                        <x-text-input id="to" name="to" type="date" class="mt-1 block w-full text-sm" :value="$filters['to'] ?? ''" />
                    </div>
                    <div class="flex items-center gap-4 sm:col-span-2 lg:col-span-3">
                        <x-primary-button>Apply filters</x-primary-button>
                        @if ($filters !== [])
                            <a href="{{ route('audit.index') }}" class="macho-inline-link text-sm">Clear</a>
                        @endif
                    </div>
                </form>
            </x-ui.card>

            <x-ui.table-shell :title="number_format($entries->total()).' '.\Illuminate\Support\Str::plural('entry', $entries->total())" :subtitle="'Times shown in '.$timezone">
                @if ($entries->isEmpty())
                    @if ($filters !== [] || $entries->total() > 0)
                        <x-ui.empty-state label="Audit log" title="No matching entries" message="Try different filters or clear them." action="Clear filters" :href="route('audit.index')" />
                    @else
                        <x-ui.empty-state label="Audit log" title="No activity yet" message="Changes made by staff, the system and integrations will appear here." />
                    @endif
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>When</th>
                                    <th>Action</th>
                                    <th>Record</th>
                                    <th>Operator</th>
                                    <th>Source</th>
                                    <th>Changes</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($entries as $entry)
                                    @php $changes = $presenter->changes($entry, $timezone); @endphp
                                    <tr data-audit-entry="{{ $entry->id }}" class="[&>td]:align-top">
                                        <td data-label="When" class="whitespace-nowrap">{{ $entry->created_at->setTimezone($timezone)->format('j M Y, H:i:s') }}</td>
                                        <td data-label="Action">
                                            <a href="{{ route('audit.show', [$entry->id] + $query) }}" class="macho-inline-link">{{ $format::action($entry->action) }}</a>
                                            <div class="font-mono text-xs text-slate-500">{{ $entry->action }}</div>
                                        </td>
                                        <td data-label="Record">{{ $format::record($entry) }}</td>
                                        <td data-label="Operator">{{ $format::operator($entry) }}</td>
                                        <td data-label="Source"><x-ui.status-badge status="unknown">{{ $format::source($entry->source) }}</x-ui.status-badge></td>
                                        <td data-label="Changes" class="xl:max-w-sm">
                                            @if ($changes === [])
                                                <span class="text-slate-400">—</span>
                                            @else
                                                <details>
                                                    <summary class="cursor-pointer font-bold text-slate-700">{{ count($changes) }} {{ \Illuminate\Support\Str::plural('field', count($changes)) }}</summary>
                                                    <dl class="mt-2 space-y-2 text-xs">
                                                        @foreach ($changes as $change)
                                                            <div>
                                                                <dt class="font-bold text-slate-900">{{ $change['field'] }}</dt>
                                                                <dd class="whitespace-pre-wrap break-words text-slate-500">Old: {{ \Illuminate\Support\Str::limit($change['old'] ?? '—', 160) }}</dd>
                                                                <dd class="whitespace-pre-wrap break-words text-slate-900">New: {{ \Illuminate\Support\Str::limit($change['new'] ?? '—', 160) }}</dd>
                                                            </div>
                                                        @endforeach
                                                    </dl>
                                                </details>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-ui.pagination :items="$entries" />
                @endif
            </x-ui.table-shell>
        </div>
    </div>
</x-app-layout>
