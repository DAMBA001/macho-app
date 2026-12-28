@extends('portal.layout')
@use('App\Services\Portal\PortalFormat', 'F')
@section('title', 'Usage')
@section('content')
    <h1>Usage</h1>
    <p class="lead">Your recent connections and the data they used.</p>

    <section class="card">
        <h2>This billing period</h2>
        <p class="big">{{ F::bytes((int) $subscriber->data_used_bytes) }}</p>
        <p class="muted">
            @if ($subscriber->usage_period_started_at)Since {{ F::date($subscriber->usage_period_started_at, $portal->timezone()) }}.@endif
            @if ($package?->data_cap_bytes) Allowance {{ F::bytes($package->data_cap_bytes) }}.@endif
        </p>
    </section>

    <section class="card">
        <h2>Recent sessions</h2>
        @if ($sessions->isEmpty())
            <p class="empty">No sessions yet.</p>
        @else
            <ul class="list">
                @foreach ($sessions as $session)
                    <li>
                        <div class="row">
                            <span>
                                <strong>{{ F::date($session->started_at, $portal->timezone()) }}</strong>
                                <span class="muted">
                                    {{ F::span($session->started_at, $session->stopped_at ?? now()) }}
                                    @if ($session->isOnline()) <span class="pill good">Online</span>@endif
                                </span>
                            </span>
                            <span class="end">
                                <strong>{{ F::bytes($session->totalBytes()) }}</strong>
                                <span class="muted">&darr; {{ F::bytes($session->download_bytes) }} &uarr; {{ F::bytes($session->upload_bytes) }}</span>
                            </span>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endsection
