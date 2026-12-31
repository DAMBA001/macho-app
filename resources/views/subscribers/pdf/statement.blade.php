@extends('invoicing.pdf.layout', [
    'title' => 'Account statement',
    'number' => $subscriber->account_number,
    'status' => $start->format('j M Y').' – '.$last->format('j M Y'),
])

@section('content')
@php
    $day = fn ($date) => $date?->setTimezone($timezone)->format('j M Y');
    $label = fn ($value) => ucfirst(str_replace('_', ' ', $value instanceof \BackedEnum ? (string) $value->value : (string) $value));
    $money = fn (array $amounts) => $amounts === [] ? '—' : implode(', ', array_map(fn ($amount) => $amount->format(), $amounts));
@endphp
<table class="top section">
    <tr>
        <td style="width: 55%">
            <div class="label">Subscriber</div>
            <div><strong>{{ $subscriber->name }}</strong></div>
            <div>Account {{ $subscriber->account_number }} · {{ $subscriber->username }}</div>
            @foreach (array_filter([$subscriber->phone, $subscriber->email, $subscriber->address]) as $line)
                <div>{{ $line }}</div>
            @endforeach
        </td>
        <td class="right">
            @if ($subscriber->package)
                <div><span class="label">Package</span> {{ $subscriber->package->name }}</div>
            @endif
            <div><span class="label">Generated</span> {{ $generatedAt->format('j M Y, H:i T') }}</div>
        </td>
    </tr>
</table>

@if ($totals !== null)
    <table class="items section">
        <thead>
            <tr>
                <th>Invoiced</th>
                <th>Payments received</th>
                <th>Net ledger</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td><strong>{{ $money($totals['invoiced']) }}</strong></td>
                <td><strong>{{ $money($totals['received']) }}</strong></td>
                <td><strong>{{ $money($totals['ledger']) }}</strong></td>
            </tr>
        </tbody>
    </table>
@endif

<div class="section">
    <div class="label" style="margin-bottom: 6px;">Invoices</div>
    @if ($sections['invoices']['rows']->isEmpty())
        <div class="muted">No invoices in this period.</div>
    @else
        <table class="items">
            <thead>
                <tr>
                    <th>Issued</th>
                    <th>Invoice</th>
                    <th>Status</th>
                    <th class="right">Total</th>
                    <th class="right">Paid</th>
                    <th class="right">Balance</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($sections['invoices']['rows'] as $invoice)
                    <tr>
                        <td style="white-space: nowrap;">{{ $day($invoice->issued_at) }}</td>
                        <td>{{ $invoice->number }}@if ($invoice->package)<div class="muted">{{ $invoice->package->name }}</div>@endif</td>
                        <td>{{ $label($invoice->status) }}</td>
                        <td class="right">{{ $invoice->total()->format() }}</td>
                        <td class="right">{{ $invoice->paid()->format() }}</td>
                        <td class="right">{{ $invoice->isOpen() ? $invoice->balance()->format() : '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if ($sections['invoices']['truncated'])
            <div class="muted">Only the first {{ $limit }} invoices are listed. Choose a shorter period to see the rest.</div>
        @endif
    @endif
</div>

<div class="section">
    <div class="label" style="margin-bottom: 6px;">Payments</div>
    @if ($sections['payments']['rows']->isEmpty())
        <div class="muted">No payments in this period.</div>
    @else
        <table class="items">
            <thead>
                <tr>
                    <th>Received</th>
                    <th>Receipt</th>
                    <th>Method</th>
                    <th>Status</th>
                    <th class="right">Amount</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($sections['payments']['rows'] as $payment)
                    <tr>
                        <td style="white-space: nowrap;">{{ $day($payment->confirmed_at) }}</td>
                        <td>{{ \App\Services\Invoicing\BillingDocuments::receiptReference($payment) }}<div class="muted">{{ $payment->invoice ? 'Invoice '.$payment->invoice->number : ($payment->package?->name ?? $label($payment->purpose)) }}</div></td>
                        <td>{{ $label($payment->method) }}</td>
                        <td>{{ $label($payment->status) }}</td>
                        <td class="right">{{ $payment->amount()->format() }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if ($sections['payments']['truncated'])
            <div class="muted">Only the first {{ $limit }} payments are listed. Choose a shorter period to see the rest.</div>
        @endif
    @endif
</div>

<div class="section">
    <div class="label" style="margin-bottom: 6px;">Ledger entries</div>
    @if ($sections['ledger']['rows']->isEmpty())
        <div class="muted">No ledger entries in this period.</div>
    @else
        <table class="items">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Description</th>
                    <th class="right">Amount</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($sections['ledger']['rows'] as $entry)
                    <tr>
                        <td style="white-space: nowrap;">{{ $day($entry->occurred_at) }}</td>
                        <td>{{ $label($entry->type) }}</td>
                        <td>{{ $entry->description ?: '—' }}</td>
                        <td class="right">{{ $entry->amount()->format() }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if ($sections['ledger']['truncated'])
            <div class="muted">Only the first {{ $limit }} ledger entries are listed. Choose a shorter period to see the rest.</div>
        @endif
    @endif
</div>

@if ($brand['terms'])
    <div class="section">
        <div class="label">Terms</div>
        <div class="text terms">{{ $brand['terms'] }}</div>
    </div>
@endif
@endsection
