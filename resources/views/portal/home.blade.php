@extends('portal.layout')
@use('App\Services\Portal\PortalFormat', 'F')
@section('title', 'Home')
@php
    $tz = $portal->timezone();
    $state = match (true) {
        $subscriber->status === \App\Enums\SubscriberStatus::Paused => ['Paused', 'warn'],
        $subscriber->isExpired() => ['Expired', 'bad'],
        $subscriber->expires_at !== null && $subscriber->expires_at->isPast() => ['Grace period', 'warn'],
        default => ['Active', 'good'],
    };
@endphp
@section('content')
    <h1>Hello, {{ $subscriber->name }}</h1>
    <p class="lead">Account {{ $subscriber->account_number }}</p>

    @if ($openInvoices > 0)
        <div class="notice warn">You have {{ $openInvoices }} unpaid {{ \Illuminate\Support\Str::plural('invoice', $openInvoices) }}. <a href="{{ $portal->url('billing') }}">View billing</a></div>
    @endif

    <div class="grid two">
        <div>
            <section class="card" data-connection="{{ $online ? 'online' : 'offline' }}">
                <div class="status">
                    <span class="dot {{ $online ? 'on' : '' }}" aria-hidden="true"></span>
                    <div>
                        <strong>{{ $online ? 'Connected' : 'Not connected' }}</strong>
                        <span class="muted">
                            @if ($online)
                                Online since {{ F::date($online->started_at, $tz) }}
                            @elseif ($subscriber->last_online_at)
                                Last online {{ F::date($subscriber->last_online_at, $tz) }}
                            @else
                                Your connection is offline right now.
                            @endif
                        </span>
                    </div>
                </div>
            </section>

            <section class="card">
                <div class="card-head">
                    <h2>{{ $package?->name ?? 'No package' }}</h2>
                    <span class="pill {{ $state[1] }}">{{ $state[0] }}</span>
                </div>
                <dl class="facts">
                    <div><dt>{{ $subscriber->expires_at?->isPast() ? 'Expired' : 'Expires' }}</dt><dd>{{ $subscriber->expires_at ? F::date($subscriber->expires_at, $tz) : 'No expiry' }}</dd></div>
                    @if ($state[0] === 'Grace period')
                        <div><dt>Access ends</dt><dd>{{ F::date($subscriber->accessEndsAt(), $tz) }}</dd></div>
                    @endif
                    @if ($package)
                        @if ($speed = F::speed($package->download_kbps))
                            <div><dt>Speed</dt><dd>{{ $speed }}</dd></div>
                        @endif
                        <div><dt>Period</dt><dd>{{ F::duration($package) }}</dd></div>
                    @endif
                    <div><dt>Data used</dt><dd>{{ F::bytes((int) $subscriber->data_used_bytes) }}@if ($package?->data_cap_bytes) of {{ F::bytes($package->data_cap_bytes) }}@endif</dd></div>
                </dl>
                @if ($offer)
                    <a class="btn" href="{{ $portal->url('renew') }}">Renew for {{ $offer['amount']->format() }}</a>
                @else
                    <a class="btn ghost" href="{{ $portal->url('renew') }}">Redeem a voucher</a>
                @endif
            </section>
        </div>

        <section class="card">
            <div class="card-head">
                <h2>Recent payments</h2>
                <a href="{{ $portal->url('billing') }}">See all</a>
            </div>
            @if ($payments->isEmpty())
                <p class="empty">No payments yet.</p>
            @else
                <ul class="list">
                    @foreach ($payments as $payment)
                        @include('portal.partials.payment-row', ['payment' => $payment])
                    @endforeach
                </ul>
            @endif
        </section>
    </div>
@endsection
