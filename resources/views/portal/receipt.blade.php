@extends('portal.layout')
@use('App\Services\Portal\PortalFormat', 'F')
@section('title', 'Receipt')
@section('width', 'narrow')
@section('content')
    <a class="back" href="{{ $portal->url('billing') }}">&larr; Billing</a>
    <h1>Receipt</h1>
    <p class="lead">{{ $reference }}</p>
    <section class="card">
        <p class="big">{{ $payment->amount()->format() }}</p>
        <p class="lead">Paid {{ F::date($payment->confirmed_at ?? $payment->created_at, $portal->timezone()) }}</p>
        <dl class="facts">
            <div><dt>For</dt><dd>{{ $payment->package?->name ?? F::label($payment->purpose) }}</dd></div>
            <div><dt>Method</dt><dd>{{ F::label($payment->method) }}</dd></div>
            @if ($payment->payer_phone)
                <div><dt>Paid from</dt><dd>{{ $payment->payer_phone }}</dd></div>
            @endif
            @if ($payment->invoice && (int) $payment->invoice->subscriber_id === (int) $subscriber->id)
                <div><dt>Invoice</dt><dd><a href="{{ $portal->url('invoices.show', ['invoice' => $payment->invoice->id]) }}">{{ $payment->invoice->number }}</a></dd></div>
            @endif
        </dl>
        <a class="btn" href="{{ $portal->url('receipts.pdf', ['payment' => $payment->id]) }}">Download PDF</a>
    </section>
@endsection
