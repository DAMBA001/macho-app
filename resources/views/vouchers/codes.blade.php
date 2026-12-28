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
                <p class="mt-2 text-sm">Every voucher across your batches.</p>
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

            @can('vouchers.manage')
                <x-ui.card>
                    <form method="POST" action="{{ route('vouchers.lookup') }}" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                        @csrf
                        <div class="flex-1">
                            <x-input-label for="lookup_code" value="Find a code" />
                            <x-text-input id="lookup_code" name="code" type="text" maxlength="64" required autocomplete="off" class="mt-1 block w-full font-mono text-sm uppercase" placeholder="Enter the full voucher code" />
                        </div>
                        <x-primary-button>Find</x-primary-button>
                    </form>
                </x-ui.card>
            @endcan

            <x-ui.card>
                <form method="GET" action="{{ route('vouchers.codes') }}" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4 lg:items-end">
                    <div>
                        <x-input-label for="q" value="Search" />
                        <x-text-input id="q" name="q" type="search" class="mt-1 block w-full text-sm" :value="$filters['q'] ?? ''" placeholder="Batch or subscriber" />
                    </div>
                    <div>
                        <x-input-label for="status" value="Status" />
                        <select id="status" name="status" class="{{ $select }}">
                            <option value="">All statuses</option>
                            @foreach ($statuses as $status)
                                <option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ ucfirst($status->value) }}</option>
                            @endforeach
                        </select>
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
                        <x-input-label for="batch_id" value="Batch" />
                        <select id="batch_id" name="batch_id" class="{{ $select }}">
                            <option value="">All batches</option>
                            @foreach ($batches as $option)
                                <option value="{{ $option->id }}" @selected((string) ($filters['batch_id'] ?? '') === (string) $option->id)>{{ $option->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="flex items-center gap-4 sm:col-span-2 lg:col-span-4">
                        <x-primary-button>Apply filters</x-primary-button>
                        @if ($filtered)
                            <a href="{{ route('vouchers.codes') }}" class="macho-inline-link text-sm">Clear</a>
                        @endif
                    </div>
                </form>
            </x-ui.card>

            <x-ui.table-shell :title="$vouchers->total().' '.\Illuminate\Support\Str::plural('voucher', $vouchers->total())" :subtitle="'Times shown in '.$timezone">
                @if ($vouchers->isEmpty())
                    @if ($filtered)
                        <x-ui.empty-state label="Vouchers" title="No matching vouchers" message="Try a different search or clear the filters." action="Clear filters" :href="route('vouchers.codes')" />
                    @else
                        <x-ui.empty-state label="Vouchers" title="No vouchers yet" message="Vouchers will appear here once a batch is generated." />
                    @endif
                @else
                    @include('vouchers.partials.table')
                @endif
            </x-ui.table-shell>
        </div>
    </div>
</x-app-layout>
