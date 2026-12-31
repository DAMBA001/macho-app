@extends('invoicing.pdf.layout', [
    'title' => 'Invoice',
    'number' => $invoice->number,
    'status' => ucfirst($invoice->status->value),
])

@section('content')
@php
    $day = fn ($date) => $date?->setTimezone($brand['timezone'])->format('j M Y');
    $subscriber = $invoice->subscriber;
    $rate = \App\Services\Invoicing\InvoicingSettings::percent($invoice->tax_rate_bps);
@endphp
<table class="top section">
    <tr>
        <td style="width: 55%">
            <div class="label">Billed to</div>
            @if ($subscriber)
                <div><strong>{{ $subscriber->name }}</strong></div>
                <div>Account {{ $subscriber->account_number }}</div>
                @foreach (array_filter([$subscriber->phone, $subscriber->email, $subscriber->address]) as $line)
                    <div>{{ $line }}</div>
                @endforeach
            @else
                <div class="muted">No subscriber linked</div>
            @endif
        </td>
        <td class="right">
            <div><span class="label">Issued</span> {{ $day($invoice->issued_at) }}</div>
            <div><span class="label">Due</span> {{ $day($invoice->due_at) }}</div>
            @if ($invoice->period_start && $invoice->period_end)
                <div><span class="label">Service period</span> {{ $day($invoice->period_start) }} – {{ $day($invoice->period_end) }}</div>
            @endif
            @if ($invoice->paid_at)
                <div><span class="label">Paid</span> {{ $day($invoice->paid_at) }}</div>
            @endif
            @if ($invoice->cancelled_at)
                <div><span class="label">Cancelled</span> {{ $day($invoice->cancelled_at) }}</div>
            @endif
        </td>
    </tr>
</table>

<table class="items section">
    <thead>
        <tr>
            <th style="width: 50%">Description</th>
            <th class="right">Qty</th>
            <th class="right">Unit price</th>
            <th class="right">Amount</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($invoice->items as $item)
            <tr>
                <td>{{ $item->description }}</td>
                <td class="right">{{ $item->quantity }}</td>
                <td class="right">{{ $item->unitPrice($invoice->currency)->format() }}</td>
                <td class="right">{{ $item->total($invoice->currency)->format() }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<table class="totals">
    <tr><td>Subtotal</td><td class="right">{{ $invoice->subtotal()->format() }}</td></tr>
    <tr><td>Tax ({{ $rate }}%)</td><td class="right">{{ $invoice->tax()->format() }}</td></tr>
    <tr class="strong"><td>Total</td><td class="right">{{ $invoice->total()->format() }}</td></tr>
    <tr><td>Paid</td><td class="right">{{ $invoice->paid()->format() }}</td></tr>
    @if ($invoice->isOpen())
        <tr class="strong"><td>Balance due</td><td class="right">{{ $invoice->balance()->format() }}</td></tr>
    @endif
    @if (! $invoice->overpaid()->isZero())
        <tr class="strong"><td>Overpaid</td><td class="right">{{ $invoice->overpaid()->format() }}</td></tr>
    @endif
</table>

@if ($invoice->notes)
    <div class="section">
        <div class="label">Notes</div>
        <div class="text">{{ $invoice->notes }}</div>
    </div>
@endif

@if ($brand['terms'])
    <div class="section">
        <div class="label">Terms</div>
        <div class="text terms">{{ $brand['terms'] }}</div>
    </div>
@endif
@endsection
