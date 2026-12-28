@php($showBatch = $showBatch ?? true)
<div class="macho-table macho-table-stacked">
    <table class="w-full">
        <thead>
            <tr>
                <th>Code</th>
                <th>Status</th>
                @if ($showBatch)
                    <th>Batch</th>
                    <th>Package</th>
                @endif
                <th>Expires</th>
                <th>Redeemed by</th>
                <th><span class="sr-only">Actions</span></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($vouchers as $voucher)
                <tr>
                    <td data-label="Code">
                        <a href="{{ route('vouchers.show', $voucher) }}" class="macho-inline-link">@include('vouchers.partials.code')</a>
                        @cannot('vouchers.manage')
                            <div class="text-xs text-slate-500">Voucher #{{ $voucher->id }}</div>
                        @endcannot
                    </td>
                    <td data-label="Status">@include('vouchers.partials.status')</td>
                    @if ($showBatch)
                        <td data-label="Batch">
                            <a href="{{ route('vouchers.batches.show', $voucher->voucher_batch_id) }}" class="macho-inline-link">{{ $voucher->batch?->name }}</a>
                        </td>
                        <td data-label="Package">{{ $voucher->package?->name }}{{ $voucher->package?->trashed() ? ' (archived)' : '' }}</td>
                    @endif
                    <td data-label="Expires" class="whitespace-nowrap">{{ $voucher->expires_at?->setTimezone($timezone)->format('j M Y, H:i') ?? 'Never' }}</td>
                    <td data-label="Redeemed by">
                        @if ($voucher->subscriber)
                            {{ $voucher->subscriber->name }}
                            <div class="text-xs text-slate-500">{{ $voucher->subscriber->account_number }} · {{ $voucher->redeemed_at?->setTimezone($timezone)->format('j M Y, H:i') }}</div>
                        @elseif ($voucher->redeemed_at)
                            {{ $voucher->redeemed_at->setTimezone($timezone)->format('j M Y, H:i') }}
                        @else
                            <span class="text-slate-400">—</span>
                        @endif
                    </td>
                    <td data-label="Actions" class="whitespace-nowrap text-right">
                        <a href="{{ route('vouchers.show', $voucher) }}" class="macho-inline-link text-sm">View</a>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
<x-ui.pagination :items="$vouchers" />
