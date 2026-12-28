@extends('invoicing.pdf.layout', [
    'title' => 'Receipt',
    'number' => \App\Services\Invoicing\BillingDocuments::receiptReference($payment),
    'status' => $payment->isSimulated() ? 'Simulated payment' : 'Payment received',
])

@section('content')
@php
    $label = fn ($value) => ucfirst(str_replace('_', ' ', $value instanceof \BackedEnum ? $value->value : $value));
    $subscriber = $payment->subscriber;
    $details = array_filter([
        'Received' => ($payment->confirmed_at ?? $payment->created_at)->setTimezone($brand['timezone'])->format('j M Y, H:i T'),
        'Method' => $label($payment->method),
        'Purpose' => $label($payment->purpose),
        'Package' => $payment->package?->name,
        'Invoice' => $payment->invoice?->number,
        'Payer phone' => $payment->payer_phone,
        'Payment reference' => $payment->reference,
    ]);
@endphp
<div class="section">
    <div class="label">Received from</div>
    @if ($subscriber)
        <div><strong>{{ $subscriber->name }}</strong></div>
        <div>Account {{ $subscriber->account_number }}</div>
    @else
        <div>{{ $payment->payer_reference ?: ($payment->payer_phone ?: 'Customer') }}</div>
    @endif
</div>

<table class="items section">
    @foreach ($details as $name => $value)
        <tr>
            <td style="width: 35%" class="muted">{{ $name }}</td>
            <td>{{ $value }}</td>
        </tr>
    @endforeach
</table>

<table class="totals">
    <tr class="strong"><td>Amount received</td><td class="right">{{ $payment->amount()->format() }}</td></tr>
</table>
@endsection
