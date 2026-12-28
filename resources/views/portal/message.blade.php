@extends('portal.layout')
@section('title', $heading)
@section('width', 'narrow')
@section('content')
    <div class="card center">
        <h1>{{ $heading }}</h1>
        <p class="muted">{{ $message }}</p>
        @if ($backUrl)
            <a class="btn" href="{{ $backUrl }}">Go back</a>
        @endif
    </div>
@endsection
