@extends('hotspot.portal.layout')

@section('heading', $heading)

@section('content')
    <div class="card center">
        <p>{{ $message }}</p>
        @if ($backUrl)
            <a class="btn" href="{{ $backUrl }}">Back</a>
        @endif
    </div>
@endsection
