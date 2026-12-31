@extends('portal.layout')
@use('App\Services\Portal\PortalFormat', 'F')
@section('title', 'Billing')
@section('content')
    <h1>Billing</h1>
    <p class="lead">Your invoices and payment receipts.</p>

    <div class="grid two">
        <section class="card">
            <h2>Invoices</h2>
            @if ($invoices->isEmpty())
                <p class="empty">No invoices yet.</p>
            @else
                <ul class="list">
                    @foreach ($invoices as $invoice)
                        @php($tone = match ($invoice->status->value) { 'paid' => 'good', 'overdue' => 'bad', 'cancelled' => '', default => 'warn' })
                        <li>
                            <a class="row" href="{{ $portal->url('invoices.show', ['invoice' => $invoice->id]) }}">
                                <span>
                                    <strong>{{ $invoice->number }}</strong>
                                    <span class="muted">Due {{ F::date($invoice->due_at, $portal->timezone(), 'j M Y') }}</span>
                                </span>
                                <span class="end">
                                    <strong>{{ ($invoice->isOpen() ? $invoice->balance() : $invoice->total())->format() }}</strong>
                                    <span class="pill {{ $tone }}">{{ F::label($invoice->status) }}</span>
                                </span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
            @include('portal.partials.pager', ['items' => $invoices])
        </section>

        <section class="card">
            <h2>Receipts</h2>
            @if ($receipts->isEmpty())
                <p class="empty">No receipts yet.</p>
            @else
                <ul class="list">
                    @foreach ($receipts as $payment)
                        @include('portal.partials.payment-row', ['payment' => $payment])
                    @endforeach
                </ul>
            @endif
            @include('portal.partials.pager', ['items' => $receipts])
        </section>
    </div>
@endsection
