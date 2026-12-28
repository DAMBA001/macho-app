@extends('portal.layout')
@use('App\Services\Portal\PortalFormat', 'F')
@section('title', 'Support')
@section('content')
    <h1>Support</h1>
    <p class="lead">Ask {{ $theme['name'] }} for help and follow your requests.</p>
    <a class="btn flush" href="{{ $portal->url('tickets.create') }}">New request</a>
    <section class="card">
        <h2>Your requests</h2>
        @if ($tickets->isEmpty())
            <p class="empty">You have no support requests yet.</p>
        @else
            <ul class="list">
                @foreach ($tickets as $ticket)
                    @php($tone = match ($ticket->status->value) { 'resolved' => 'good', 'closed' => '', default => 'warn' })
                    <li>
                        <a class="row" href="{{ $portal->url('tickets.show', ['ticket' => $ticket->id]) }}">
                            <span>
                                <strong>{{ $ticket->subject }}</strong>
                                <span class="muted">{{ $ticket->number }} · {{ F::date($ticket->created_at, $portal->timezone(), 'j M Y') }}</span>
                            </span>
                            <span class="end"><span class="pill {{ $tone }}">{{ F::label($ticket->status) }}</span></span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
        @include('portal.partials.pager', ['items' => $tickets])
    </section>
@endsection
