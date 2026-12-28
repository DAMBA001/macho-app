@php
    $select = 'mt-1 block w-full text-sm';
    $filtered = collect($filters)->filter(fn ($value) => filled($value))->isNotEmpty();
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Billing</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Vouchers</h2>
                <p class="mt-2 text-sm">Generate, print and send single-use access codes.</p>
            </div>
            <div class="macho-page-actions">
                @can('vouchers.manage')
                    <a href="{{ route('vouchers.create') }}" class="macho-primary-action">Generate vouchers</a>
                @endcan
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('vouchers.partials.flash')
            @include('vouchers.partials.tabs')

            <div class="grid gap-4 sm:grid-cols-3">
                <x-ui.stat-card label="Unused" :value="number_format($summary['unused'])" :href="route('vouchers.codes', ['status' => 'unused'])" />
                <x-ui.stat-card label="Redeemed" :value="number_format($summary['redeemed'])"
                    :hint="$summary['redeemed_value'] ? 'Value '.$summary['redeemed_value']->format() : null"
                    :href="route('vouchers.codes', ['status' => 'redeemed'])" />
                <x-ui.stat-card label="Expired" :value="number_format($summary['expired'])" :href="route('vouchers.codes', ['status' => 'expired'])" />
            </div>

            <x-ui.card>
                <form method="GET" action="{{ route('vouchers.index') }}" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4 lg:items-end">
                    <div>
                        <x-input-label for="q" value="Batch name" />
                        <x-text-input id="q" name="q" type="search" class="mt-1 block w-full text-sm" :value="$filters['q'] ?? ''" placeholder="Search batches" />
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
                        <x-input-label for="created_by" value="Created by" />
                        <select id="created_by" name="created_by" class="{{ $select }}">
                            <option value="">Anyone</option>
                            @foreach ($creators as $creator)
                                <option value="{{ $creator->id }}" @selected((string) ($filters['created_by'] ?? '') === (string) $creator->id)>{{ $creator->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="state" value="Availability" />
                        <select id="state" name="state" class="{{ $select }}">
                            <option value="">All batches</option>
                            @foreach ($states as $value => $text)
                                <option value="{{ $value }}" @selected(($filters['state'] ?? '') === $value)>{{ $text }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="flex items-center gap-4 sm:col-span-2 lg:col-span-4">
                        <x-primary-button>Apply filters</x-primary-button>
                        @if ($filtered)
                            <a href="{{ route('vouchers.index') }}" class="macho-inline-link text-sm">Clear</a>
                        @endif
                    </div>
                </form>
            </x-ui.card>

            <x-ui.table-shell :title="$batches->total().' '.\Illuminate\Support\Str::plural('batch', $batches->total())" :subtitle="'Times shown in '.$timezone">
                @if ($batches->isEmpty())
                    @if ($filtered)
                        <x-ui.empty-state label="Vouchers" title="No matching batches" message="Try a different search or clear the filters." action="Clear filters" :href="route('vouchers.index')" />
                    @elseif (auth()->user()->can('vouchers.manage'))
                        <x-ui.empty-state label="Vouchers" title="No vouchers yet" message="Generate a batch of codes for one of your packages." action="Generate vouchers" :href="route('vouchers.create')" />
                    @else
                        <x-ui.empty-state label="Vouchers" title="No vouchers yet" message="Voucher batches will appear here." />
                    @endif
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>Batch</th>
                                    <th>Package</th>
                                    <th>Price</th>
                                    <th>Unused</th>
                                    <th>Redeemed</th>
                                    <th>Expires</th>
                                    <th>Created</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($batches as $batch)
                                    <tr>
                                        <td data-label="Batch"><a href="{{ route('vouchers.batches.show', $batch) }}" class="macho-inline-link font-semibold">{{ $batch->name }}</a></td>
                                        <td data-label="Package">{{ $batch->package?->name }}{{ $batch->package?->trashed() ? ' (archived)' : '' }}</td>
                                        <td data-label="Price" class="whitespace-nowrap">{{ $batch->unitPrice()->format() }}</td>
                                        <td data-label="Unused">{{ $batch->unused_count }} <span class="text-slate-500">of {{ $batch->vouchers_count }}</span></td>
                                        <td data-label="Redeemed">{{ $batch->redeemed_count }}</td>
                                        <td data-label="Expires" class="whitespace-nowrap">
                                            {{ $batch->expires_at?->setTimezone($timezone)->format('j M Y, H:i') ?? 'Never' }}
                                            @if ($batch->isExpired())
                                                <div><x-ui.status-badge status="warning">Expired</x-ui.status-badge></div>
                                            @endif
                                        </td>
                                        <td data-label="Created" class="whitespace-nowrap">
                                            {{ $batch->created_at?->setTimezone($timezone)->format('j M Y, H:i') }}
                                            <div class="text-xs text-slate-500">{{ $batch->creator?->name ?? 'System' }}</div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-ui.pagination :items="$batches" />
                @endif
            </x-ui.table-shell>
        </div>
    </div>
</x-app-layout>
