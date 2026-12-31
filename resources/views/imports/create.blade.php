@php
    $columns = [
        'type' => 'Required. pppoe or hotspot.',
        'name' => 'Required. The customer\'s name.',
        'username' => 'Optional. Letters, numbers and . _ - @ +. Left blank, one is generated.',
        'password' => 'Optional. 4 to 64 characters. Left blank, one is generated.',
        'phone' => 'Optional. A local number or one starting with +.',
        'email' => 'Optional.',
        'address' => 'Optional.',
        'package' => 'Optional. The name of a live or hidden package.',
        'router' => 'Optional. The name of one of your routers.',
        'expires_at' => 'Optional. 2027-01-31 or 2027-01-31 18:00 in '.$timezone.'. A date alone means midnight at the start of that day. Left blank, the subscriber starts expired.',
    ];
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Customers</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Import subscribers</h2>
                <p class="mt-2 text-sm">Upload a CSV file, check the preview, then create the subscribers.</p>
            </div>
            <div class="macho-page-actions">
                @can('subscribers.view')
                    <a href="{{ route('subscribers.index') }}" class="macho-dark-action">Back to subscribers</a>
                @endcan
                <a href="{{ route('imports.template') }}" class="macho-primary-action">Download template</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @if (session('success'))
                <x-ui.alert-banner>{{ session('success') }}</x-ui.alert-banner>
            @endif

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-5">
                <x-ui.card class="lg:col-span-2 self-start" title="Upload a CSV file" subtitle="Nothing is created until you confirm the preview.">
                    <form method="POST" action="{{ route('imports.store') }}" enctype="multipart/form-data" class="space-y-4">
                        @csrf
                        <div>
                            <x-input-label for="file" value="CSV file" />
                            <input id="file" name="file" type="file" accept=".csv,text/csv" required class="mt-1 block w-full border p-2 text-sm" />
                            <p class="macho-form-help">Up to {{ number_format($maxRows) }} rows and {{ \Illuminate\Support\Number::fileSize($maxKilobytes * 1024) }}. The file is stored privately and deleted when the import finishes.</p>
                            <x-input-error :messages="$errors->get('file')" class="mt-2" />
                        </div>
                        <x-primary-button>Preview import</x-primary-button>
                    </form>
                </x-ui.card>

                <x-ui.card class="lg:col-span-3" title="Columns" subtitle="Keep every column from the template in the header row.">
                    <dl class="divide-y divide-slate-100 text-sm">
                        @foreach ($columns as $column => $help)
                            <div class="grid gap-1 py-2 sm:grid-cols-4 sm:gap-4">
                                <dt class="font-mono text-xs font-bold text-slate-900">{{ $column }}</dt>
                                <dd class="text-slate-600 sm:col-span-3">{{ $help }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </x-ui.card>
            </div>

            <x-ui.table-shell title="Recent imports" :subtitle="'Times shown in '.$timezone">
                @if ($recent->isEmpty())
                    <x-ui.empty-state label="Imports" title="No imports yet" message="Files you upload will be listed here with their results." />
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>File</th>
                                    <th>Status</th>
                                    <th>Rows</th>
                                    <th>Created</th>
                                    <th>Failed</th>
                                    <th>Uploaded</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($recent as $import)
                                    <tr>
                                        <td data-label="File"><a href="{{ route('imports.show', $import) }}" class="macho-inline-link">{{ $import->filename }}</a></td>
                                        <td data-label="Status">@include('imports.partials.status')</td>
                                        <td data-label="Rows">{{ number_format($import->total_rows) }}</td>
                                        <td data-label="Created">{{ $import->hasRun() ? number_format($import->created_rows) : '—' }}</td>
                                        <td data-label="Failed">{{ $import->hasRun() ? number_format($import->failed_rows) : '—' }}</td>
                                        <td data-label="Uploaded">
                                            {{ $import->created_at->copy()->setTimezone($timezone)->format('j M Y, H:i') }}
                                            @if ($import->user)<div class="text-xs text-slate-500">{{ $import->user->name }}</div>@endif
                                        </td>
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
