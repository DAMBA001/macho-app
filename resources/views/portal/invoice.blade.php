@extends('portal.layout')
@use('App\Services\Portal\PortalFormat', 'F')
@section('title', 'Invoice '.$invoice->number)
@php($tz = $portal->timezone())
@section('content')
    <a class="back" href="{{ $portal->url('billing') }}">&larr; Billing</a>
    <h1>Invoice {{ $invoice->number }}</h1>
    <p class="lead">{{ F::label($invoice->status) }} · Issued {{ F::date($invoice->issued_at, $tz, 'j M Y') }}</p>

    <div class="grid two">
        <section class="card">
            @if ($invoice->items->isNotEmpty())
                <ul class="list">
                    @foreach ($invoice->items as $item)
                        <li>
                            <div class="row">
                                <span><strong>{{ $item->description }}</strong><span class="muted">{{ $item->quantity }} × {{ $item->unitPrice($invoice->currency)->format() }}</span></span>
                                <span class="end"><strong>{{ $item->total($invoice->currency)->format() }}</strong></span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
            <dl class="facts">
                <div><dt>Due</dt><dd>{{ F::date($invoice->due_at, $tz, 'j M Y') }}</dd></div>
                @if ($invoice->period_start && $invoice->period_end)
                    <div><dt>Service period</dt><dd>{{ F::date($invoice->period_start, $tz, 'j M Y') }} – {{ F::date($invoice->period_end, $tz, 'j M Y') }}</dd></div>
                @endif
                <div><dt>Subtotal</dt><dd>{{ $invoice->subtotal()->format() }}</dd></div>
                @if ($invoice->tax_minor > 0)
                    <div><dt>Tax</dt><dd>{{ $invoice->tax()->format() }}</dd></div>
                @endif
                <div><dt>Total</dt><dd>{{ $invoice->total()->format() }}</dd></div>
                <div><dt>Paid</dt><dd>{{ $invoice->paid()->format() }}</dd></div>
                @if ($invoice->isOpen())
                    <div><dt>Balance</dt><dd>{{ $invoice->balance()->format() }}</dd></div>
                @endif
            </dl>
            @if (filled($invoice->notes))
                <p class="text muted">{{ $invoice->notes }}</p>
            @endif
            <a class="btn ghost" href="{{ $portal->url('invoices.pdf', ['invoice' => $invoice->id]) }}">Download PDF</a>
        </section>

        <div>
            @if ($payable)
                <section class="card">
                    <h2>Pay this invoice</h2>
                    @include('portal.partials.pay-form', ['action' => $portal->url('invoices.pay', ['invoice' => $invoice->id]), 'button' => 'Pay '.$invoice->balance()->format()])
                </section>
            @elseif ($errors->has('payment') || $errors->has('payer_phone'))
                <div class="notice bad" role="alert">{{ $errors->first('payment') ?: $errors->first('payer_phone') }}</div>
            @endif

            @if ($receipts->isNotEmpty())
                <section class="card">
                    <h2>Payments</h2>
                    <ul class="list">
                        @foreach ($receipts as $payment)
                            @include('portal.partials.payment-row', ['payment' => $payment])
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>
    </div>
@endsection
