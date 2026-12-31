@php
    $format = \App\Services\Audit\AuditEntryPresenter::class;
    $details = [
        'When' => $entry->created_at->setTimezone($timezone)->format('j M Y, H:i:s'),
        'Operator' => $format::operator($entry),
        'Source' => $format::source($entry->source),
        'IP address' => $entry->ip_address,
        'Browser' => $entry->user_agent,
    ];
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="min-w-0">
                <p class="macho-section-title">Audit log</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $format::action($entry->action) }}</h2>
                <p class="mt-2 font-mono text-sm break-all">{{ $entry->action }}</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ $back }}" class="macho-dark-action">Back to audit log</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <x-ui.card title="Entry" :subtitle="'Times shown in '.$timezone">
                <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div>
                        <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Record</dt>
                        <dd class="mt-1 text-sm text-slate-900">
                            @if ($subjectLink)
                                <a href="{{ $subjectLink }}" class="macho-inline-link">{{ $format::record($entry) }}</a>
                            @else
                                {{ $format::record($entry) }}
                            @endif
                        </dd>
                    </div>
                    @foreach ($details as $label => $detail)
                        <div>
                            <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ $label }}</dt>
                            <dd class="mt-1 text-sm text-slate-900 break-words">{{ $detail ?: '—' }}</dd>
                        </div>
                    @endforeach
                </dl>
            </x-ui.card>

            <x-ui.table-shell title="Changes">
                @if ($changes === [])
                    <x-ui.empty-state label="Audit log" title="No values recorded" message="This action did not record old or new values." />
                @else
                    @include('audit.partials.changes')
                @endif
            </x-ui.table-shell>

            @if ($context !== [])
                <x-ui.card title="Context">
                    <dl class="grid gap-4 sm:grid-cols-2">
                        @foreach ($context as $label => $value)
                            <div>
                                <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ $label }}</dt>
                                <dd class="mt-1 whitespace-pre-wrap break-words text-sm text-slate-900">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </x-ui.card>
            @endif
        </div>
    </div>
</x-app-layout>
