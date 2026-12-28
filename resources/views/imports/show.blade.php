@php
    $plural = fn (int $count, string $word) => number_format($count).' '.\Illuminate\Support\Str::plural($word, $count);
    $show = fn ($value) => filled($value) ? $value : '—';
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="min-w-0">
                <p class="macho-section-title">Customers</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $import->isPreview() ? 'Preview import' : 'Subscriber import' }}</h2>
                <p class="mt-2 text-sm break-words">{{ $import->filename }} · uploaded {{ $import->created_at->copy()->setTimezone($timezone)->format('j M Y, H:i') }}@if ($import->user) by {{ $import->user->name }}@endif</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('imports.create') }}" class="macho-dark-action">All imports</a>
                @if ($import->created_rows > 0 && auth()->user()->can('subscribers.view'))
                    <a href="{{ route('subscribers.index') }}" class="macho-primary-action">View subscribers</a>
                @endif
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @if (session('success'))
                <x-ui.alert-banner>{{ session('success') }}</x-ui.alert-banner>
            @endif
            @if ($errors->any())
                <x-ui.alert-banner tone="danger">{{ $errors->first() }}</x-ui.alert-banner>
            @endif

            @if ($import->isPreview())
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <x-ui.stat-card label="Rows in file" :value="number_format($import->total_rows)" />
                    <x-ui.stat-card label="Ready to import" :value="number_format($valid)" />
                    <x-ui.stat-card label="Rows with errors" :value="number_format($invalid)" />
                </div>

                <x-ui.card title="Confirm import" :subtitle="'This preview expires at '.$import->expires_at->setTimezone($timezone)->format('H:i').' ('.$timezone.').'">
                    @if ($valid === 0)
                        <x-ui.alert-banner tone="danger" class="mb-4">No rows can be imported. Fix the errors below and upload the file again.</x-ui.alert-banner>
                    @elseif ($invalid > 0)
                        <x-ui.alert-banner tone="warning" class="mb-4">{{ $plural($invalid, 'row') }} with errors will be skipped. To include them, discard this preview, fix the file and upload it again.</x-ui.alert-banner>
                    @else
                        <p class="mb-4 text-sm text-slate-600">Every row is valid. Subscribers are created in the background once you confirm.</p>
                    @endif

                    <div class="flex flex-col gap-3 sm:flex-row">
                        @if ($valid > 0)
                            <form method="POST" action="{{ route('imports.confirm', $import) }}">
                                @csrf
                                <x-primary-button>Import {{ $plural($valid, 'subscriber') }}</x-primary-button>
                            </form>
                        @endif
                        <form method="POST" action="{{ route('imports.destroy', $import) }}">
                            @csrf
                            @method('DELETE')
                            <x-secondary-button type="submit">Discard preview</x-secondary-button>
                        </form>
                    </div>
                </x-ui.card>

                <x-ui.table-shell title="Rows" :subtitle="'Passwords are hidden. Expiry times are shown in '.$timezone.'.'">
                    <nav class="mb-4 flex flex-wrap gap-2" aria-label="Filter rows">
                        @foreach (['all' => 'All rows', 'valid' => 'Valid', 'invalid' => 'With errors'] as $key => $label)
                            <a href="{{ route('imports.show', [$import, 'rows' => $key]) }}"
                               class="{{ $filter === $key ? 'macho-primary-action' : 'macho-secondary-action' }}"
                               @if ($filter === $key) aria-current="page" @endif>{{ $label }}</a>
                        @endforeach
                    </nav>

                    @if ($rows->isEmpty())
                        <x-ui.empty-state label="Import preview" title="No rows here" message="Choose another filter to see the rest of the file." />
                    @else
                        <div class="macho-table macho-table-stacked">
                            <table class="w-full">
                                <thead>
                                    <tr>
                                        <th>Row</th>
                                        <th>Subscriber</th>
                                        <th>Contact</th>
                                        <th>Service</th>
                                        <th>Expires</th>
                                        <th>Check</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        @php $d = $row['display']; @endphp
                                        <tr data-import-row="{{ $row['row'] }}">
                                            <td data-label="Row" class="whitespace-nowrap"><span class="macho-id">{{ $row['row'] }}</span></td>
                                            <td data-label="Subscriber">
                                                <div class="font-bold text-slate-900">{{ $show($d['name']) }}</div>
                                                <div class="text-xs text-slate-500">{{ $d['username'] !== '' ? $d['username'] : 'Generated username' }} · {{ $show($d['type']) }}</div>
                                                <div class="text-xs text-slate-500">Password: {{ $d['password'] }}</div>
                                            </td>
                                            <td data-label="Contact">
                                                <div>{{ $show($d['phone']) }}</div>
                                                @if (filled($d['email']))<div class="text-xs text-slate-500">{{ $d['email'] }}</div>@endif
                                                @if (filled($d['address']))<div class="text-xs text-slate-500">{{ $d['address'] }}</div>@endif
                                            </td>
                                            <td data-label="Service">
                                                <div>{{ $show($d['package']) }}</div>
                                                <div class="text-xs text-slate-500">Router: {{ $show($d['router']) }}</div>
                                            </td>
                                            <td data-label="Expires">{{ filled($d['expires_at']) ? $d['expires_at'] : 'Starts expired' }}</td>
                                            <td data-label="Check">
                                                @if ($row['errors'] === [])
                                                    <x-ui.status-badge status="success">Valid</x-ui.status-badge>
                                                @else
                                                    <x-ui.status-badge status="failed">{{ $plural(count($row['errors']), 'error') }}</x-ui.status-badge>
                                                    <ul class="mt-2 list-disc space-y-1 pl-4 text-xs text-red-700">
                                                        @foreach ($row['errors'] as $error)
                                                            <li>{{ $error }}</li>
                                                        @endforeach
                                                    </ul>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <x-ui.pagination :items="$rows" />
                    @endif
                </x-ui.table-shell>
            @elseif ($import->hasRun())
                <x-ui.card :title="$import->isActive() ? 'Import progress' : 'Import summary'"
                    :subtitle="$import->confirmer ? 'Started by '.$import->confirmer->name : null">
                    <div data-import-progress="{{ $import->status }}"
                        @if ($import->isActive())
                            x-data="{
                                status: @js($import->status),
                                processed: {{ $import->processed_rows }},
                                created: {{ $import->created_rows }},
                                failed: {{ $import->failed_rows }},
                                percent: {{ $import->percent() }},
                                async refresh() {
                                    if (document.hidden) return;
                                    try {
                                        const response = await fetch(@js(route('imports.progress', $import)), { headers: { Accept: 'application/json' } });
                                        if (! response.ok || response.redirected) return;
                                        const next = await response.json();
                                        if (! next.active) { window.location.reload(); return; }
                                        Object.assign(this, { status: next.status, processed: next.processed, created: next.created, failed: next.failed, percent: next.percent });
                                    } catch (e) {}
                                },
                            }"
                            x-init="setInterval(() => refresh(), {{ $refreshSeconds * 1000 }})"
                        @endif>
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            @if ($import->isActive())
                                <x-ui.status-badge status="pending"><span x-text="status === 'running' ? 'Importing' : 'Queued'">{{ $import->status === 'running' ? 'Importing' : 'Queued' }}</span></x-ui.status-badge>
                            @else
                                @include('imports.partials.status')
                            @endif
                            <p class="text-sm text-slate-600" aria-live="polite">
                                <span @if ($import->isActive()) x-text="processed.toLocaleString()" @endif>{{ number_format($import->processed_rows) }}</span>
                                of {{ number_format($import->valid_rows) }} rows processed
                            </p>
                        </div>

                        <div class="macho-progress mt-4" role="progressbar" aria-valuemin="0" aria-valuemax="100"
                             aria-valuenow="{{ $import->percent() }}" @if ($import->isActive()) x-bind:aria-valuenow="percent" @endif>
                            <div class="macho-progress-fill" style="width: {{ $import->percent() }}%"
                                 @if ($import->isActive()) x-bind:style="'width: ' + percent + '%'" @endif></div>
                        </div>

                        @if ($import->error)
                            <x-ui.alert-banner tone="danger" class="mt-4">{{ $import->error }} Rows that were not processed count as failed.</x-ui.alert-banner>
                        @endif

                        <dl class="mt-6 grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4">
                                <dt class="text-xs font-bold uppercase tracking-wide text-emerald-800">Created</dt>
                                <dd class="mt-1 text-2xl font-black text-emerald-900" @if ($import->isActive()) x-text="created.toLocaleString()" @endif>{{ number_format($import->created_rows) }}</dd>
                            </div>
                            <div class="rounded-2xl border border-red-200 bg-red-50 p-4">
                                <dt class="text-xs font-bold uppercase tracking-wide text-red-800">Failed</dt>
                                <dd class="mt-1 text-2xl font-black text-red-900" @if ($import->isActive()) x-text="failed.toLocaleString()" @endif>{{ number_format($import->failed_rows) }}</dd>
                            </div>
                            <div class="rounded-2xl border border-slate-200 bg-slate-50 p-4">
                                <dt class="text-xs font-bold uppercase tracking-wide text-slate-600">Skipped from preview</dt>
                                <dd class="mt-1 text-2xl font-black text-slate-900">{{ number_format($import->skipped_rows) }}</dd>
                            </div>
                        </dl>

                        @if ($import->isActive())
                            <p class="macho-form-help mt-4">You can leave this page. The import keeps running. <a href="{{ route('imports.show', $import) }}" class="macho-inline-link">Refresh</a></p>
                        @elseif ($import->finished_at)
                            <p class="macho-form-help mt-4">Finished {{ $import->finished_at->setTimezone($timezone)->format('j M Y, H:i') }} ({{ $timezone }}). The uploaded file has been deleted.</p>
                        @endif
                    </div>
                </x-ui.card>

                @if ($rows->isNotEmpty())
                    <x-ui.table-shell title="Rows not imported" :subtitle="$plural($rows->total(), 'row')">
                        <div class="macho-table macho-table-stacked">
                            <table class="w-full">
                                <thead>
                                    <tr>
                                        <th>Row</th>
                                        <th>Subscriber</th>
                                        <th>Result</th>
                                        <th>Reason</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        <tr>
                                            <td data-label="Row" class="whitespace-nowrap"><span class="macho-id">{{ $row['row'] }}</span></td>
                                            <td data-label="Subscriber">
                                                <div class="font-bold text-slate-900">{{ $show($row['name']) }}</div>
                                                @if (filled($row['username']))<div class="text-xs text-slate-500">{{ $row['username'] }}</div>@endif
                                            </td>
                                            <td data-label="Result">
                                                <x-ui.status-badge :status="$row['stage'] === 'failed' ? 'failed' : 'warning'">{{ $row['stage'] === 'failed' ? 'Failed' : 'Skipped' }}</x-ui.status-badge>
                                            </td>
                                            <td data-label="Reason">
                                                <ul class="space-y-1 text-sm">
                                                    @foreach ($row['errors'] as $error)
                                                        <li>{{ $error }}</li>
                                                    @endforeach
                                                </ul>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <x-ui.pagination :items="$rows" />
                    </x-ui.table-shell>
                @endif
            @else
                <x-ui.empty-state label="Imports"
                    :title="$import->status === 'discarded' ? 'This preview was discarded' : 'This preview has expired'"
                    message="The uploaded file was deleted and no subscribers were created."
                    action="Upload a file" :href="route('imports.create')" />
            @endif
        </div>
    </div>
</x-app-layout>
