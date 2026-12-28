@extends('portal.layout')
@use('App\Services\Portal\PortalFormat', 'F')
@php
    $state = $payment->status->value;
    $self = $portal->url('payments.show', ['payment' => $payment->id]);
    $retry = $payment->invoice_id ? $portal->url('invoices.show', ['invoice' => $payment->invoice_id]) : $portal->url('renew');
@endphp
@section('title', 'Payment')
@section('width', 'narrow')
@section('content')
    <div class="card center" data-payment="{{ $state }}">
        @if ($state === 'pending')
            <div id="pending" data-status-url="{{ $portal->url('payments.status', ['payment' => $payment->id]) }}" data-self-url="{{ $self }}"
                 data-interval="{{ $pollSeconds }}" data-timeout="{{ $pollTimeout }}">
                <div class="spinner" aria-hidden="true"></div>
                <h1>Confirm on your phone</h1>
                <p class="big">{{ $payment->amount()->format() }}</p>
                <p class="muted">Enter your PIN on the prompt sent to <strong>{{ $payment->payer_phone }}</strong>. This page updates by itself.</p>
                <p class="muted" id="pending-status" role="status">Waiting for your payment&hellip;</p>
                <a class="btn ghost" href="{{ $self }}">Check now</a>
            </div>
        @elseif ($state === 'confirmed')
            <div class="badge" aria-hidden="true">&#10003;</div>
            <h1>Payment received</h1>
            <p class="big">{{ $payment->amount()->format() }}</p>
            @if ($payment->renews_service && $subscriber->expires_at)
                <p class="muted">Your service now runs until {{ F::date($subscriber->expires_at, $portal->timezone()) }}.</p>
            @endif
            <a class="btn" href="{{ $portal->url('home') }}">Back to home</a>
            <a class="btn ghost" href="{{ $portal->url('receipts.show', ['payment' => $payment->id]) }}">View receipt</a>
        @else
            <div class="badge bad" aria-hidden="true">!</div>
            <h1>{{ $state === 'reversed' ? 'Payment reversed' : 'Payment not completed' }}</h1>
            <p class="big">{{ $payment->amount()->format() }}</p>
            <p class="muted">{{ $state === 'reversed' ? 'This payment was reversed.' : ($payment->failure_reason ?: 'The payment was not approved.') }}</p>
            @if ($state !== 'reversed')
                <a class="btn" href="{{ $retry }}">Try again</a>
            @endif
            <a class="btn ghost" href="{{ $portal->url('home') }}">Back to home</a>
        @endif
    </div>
@endsection

@if ($state === 'pending')
    @push('scripts')
    <script nonce="{{ $nonce }}">
        (function () {
            var box = document.getElementById('pending');
            var status = document.getElementById('pending-status');
            var interval = (parseInt(box.getAttribute('data-interval'), 10) || 3) * 1000;
            var deadline = Date.now() + (parseInt(box.getAttribute('data-timeout'), 10) || 600) * 1000;
            function poll() {
                if (Date.now() > deadline) {
                    status.textContent = 'Still waiting. Tap Check now to look again.';
                    return;
                }
                fetch(box.getAttribute('data-status-url'), { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' })
                    .then(function (response) {
                        if ([401, 403, 404].indexOf(response.status) !== -1) { window.location.reload(); return null; }
                        return response.ok ? response.json() : null;
                    })
                    .then(function (data) {
                        if (data && data.settled) { window.location.replace(box.getAttribute('data-self-url')); return; }
                        setTimeout(poll, interval);
                    })
                    .catch(function () { setTimeout(poll, interval * 2); });
            }
            setTimeout(poll, interval);
        })();
    </script>
    @endpush
@endif
