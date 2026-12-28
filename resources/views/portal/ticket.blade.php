@extends('portal.layout')
@use('App\Services\Portal\PortalFormat', 'F')
@section('title', $ticket->number)
@php($tz = $portal->timezone())
@section('content')
    <a class="back" href="{{ $portal->url('tickets.index') }}">&larr; Support</a>
    <h1>{{ $ticket->subject }}</h1>
    <p class="lead">{{ $ticket->number }}@if ($category) · {{ $category }}@endif · <span class="pill">{{ F::label($ticket->status) }}</span></p>

    <ol class="thread">
        @if (filled($ticket->description))
            <li class="bubble {{ $ticket->source === 'portal' ? 'mine' : '' }}">
                <header><strong>{{ $ticket->source === 'portal' ? 'You' : $theme['name'] }}</strong><span>{{ F::date($ticket->created_at, $tz) }}</span></header>
                <p class="text">{{ $ticket->description }}</p>
            </li>
        @endif
        @foreach ($comments as $comment)
            @continue($comment->is_internal)
            @php($mine = $comment->subscriber_id !== null && (int) $comment->subscriber_id === (int) $subscriber->id)
            <li class="bubble {{ $mine ? 'mine' : '' }}">
                <header><strong>{{ $mine ? 'You' : $theme['name'] }}</strong><span>{{ F::date($comment->created_at, $tz) }}</span></header>
                <p class="text">{{ $comment->body }}</p>
            </li>
        @endforeach
    </ol>

    <section class="card">
        @if ($ticket->status === \App\Enums\TicketStatus::Closed)
            <p class="muted">This request is closed. Open a new one if you still need help.</p>
            @include('portal.partials.error', ['field' => 'body'])
            <a class="btn" href="{{ $portal->url('tickets.create') }}">New request</a>
        @else
        <form method="POST" action="{{ $portal->url('tickets.reply', ['ticket' => $ticket->id]) }}" data-once>
            @csrf
            <label class="field" for="body">Reply</label>
            <textarea id="body" name="body" maxlength="{{ config('portal.tickets.body_max') }}" required>{{ is_string(old('body')) ? old('body') : '' }}</textarea>
            @include('portal.partials.error', ['field' => 'body'])
            <button class="btn" type="submit">Send reply</button>
        </form>
        @endif
    </section>
@endsection
