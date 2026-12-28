<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Voucher batch</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight break-words">{{ $batch->name }}</h2>
                <p class="mt-2 text-sm">{{ $batch->package?->name }} · {{ $batch->unitPrice()->format() }} each</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('vouchers.index') }}" class="macho-dark-action">All batches</a>
                @can('vouchers.manage')
                    @if ($batch->unused_count > 0)
                        <a href="{{ route('vouchers.batches.print', $batch) }}" class="macho-primary-action" target="_blank" rel="noopener">Print unused vouchers</a>
                    @endif
                @endcan
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('vouchers.partials.flash')

            @if ($packageProblem)
                <x-ui.alert-banner tone="warning">{{ $packageProblem }} Vouchers in this batch cannot be redeemed.</x-ui.alert-banner>
            @endif

            <div class="grid gap-4 sm:grid-cols-3">
                <x-ui.stat-card label="Unused" :value="number_format($batch->unused_count)" :href="route('vouchers.batches.show', [$batch, 'status' => 'unused'])" />
                <x-ui.stat-card label="Redeemed" :value="number_format($batch->redeemed_count)" :href="route('vouchers.batches.show', [$batch, 'status' => 'redeemed'])" />
                <x-ui.stat-card label="Expired" :value="number_format($batch->expired_count)" :href="route('vouchers.batches.show', [$batch, 'status' => 'expired'])" />
            </div>

            <x-ui.card title="Details">
                <dl class="grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                    <div><dt class="text-slate-500">Package</dt><dd class="mt-1 font-semibold">{{ $batch->package?->name }}{{ $batch->package?->trashed() ? ' (archived)' : '' }}</dd></div>
                    <div><dt class="text-slate-500">Price per voucher</dt><dd class="mt-1 font-semibold">{{ $batch->unitPrice()->format() }}</dd></div>
                    <div><dt class="text-slate-500">Originally generated</dt><dd class="mt-1 font-semibold">{{ number_format($batch->quantity) }}</dd></div>
                    <div><dt class="text-slate-500">Expires</dt><dd class="mt-1 font-semibold">{{ $batch->expires_at?->setTimezone($timezone)->format('j M Y, H:i') ?? 'Never' }}</dd></div>
                    <div><dt class="text-slate-500">Created by</dt><dd class="mt-1 font-semibold">{{ $batch->creator?->name ?? 'System' }}</dd></div>
                    <div><dt class="text-slate-500">Created</dt><dd class="mt-1 font-semibold">{{ $batch->created_at?->setTimezone($timezone)->format('j M Y, H:i') }}</dd></div>
                    @can('revenue.view')
                        <div><dt class="text-slate-500">Redeemed value</dt><dd class="mt-1 font-semibold">{{ $batch->unitPrice()->multiply((int) $batch->redeemed_count)->format() }}</dd></div>
                    @endcan
                </dl>
            </x-ui.card>

            <x-ui.table-shell :title="$vouchers->total().' '.\Illuminate\Support\Str::plural('voucher', $vouchers->total())" :subtitle="'Times shown in '.$timezone">
                <form method="GET" action="{{ route('vouchers.batches.show', $batch) }}" class="mb-4 flex flex-wrap items-end gap-3">
                    <div>
                        <x-input-label for="status" value="Status" />
                        <select id="status" name="status" class="mt-1 block w-full text-sm">
                            <option value="">All statuses</option>
                            @foreach ($statuses as $status)
                                <option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ ucfirst($status->value) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <x-primary-button>Filter</x-primary-button>
                    @if (filled($filters['status'] ?? null))
                        <a href="{{ route('vouchers.batches.show', $batch) }}" class="macho-inline-link text-sm">Clear</a>
                    @endif
                </form>

                @if ($vouchers->isEmpty())
                    <x-ui.empty-state label="Vouchers" title="No vouchers to show" message="This batch has no vouchers with that status." />
                @else
                    @include('vouchers.partials.table', ['showBatch' => false])
                @endif
            </x-ui.table-shell>

            @can('vouchers.manage')
                @if ($batch->redeemed_count === 0)
                    <x-ui.delete-panel :action="route('vouchers.batches.destroy', $batch)" title="Delete batch"
                        message="Remove this batch and all of its vouchers. Customers will no longer be able to use these codes." label="Delete batch" />
                @else
                    <p class="text-sm text-slate-500">This batch has redeemed vouchers, so it is kept for your records.</p>
                @endif
            @endcan
        </div>
    </div>
</x-app-layout>
