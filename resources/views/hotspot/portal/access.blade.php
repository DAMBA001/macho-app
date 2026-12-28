@extends('hotspot.portal.layout')

@section('heading', $voucher ? 'Voucher accepted' : 'Welcome back')

@section('content')
    <div class="card">
        <div class="center">
            <div class="badge" aria-hidden="true">&#10003;</div>
            <h2>{{ $voucher ? 'Your access is ready' : 'You are good to go' }}</h2>
        </div>
        @include('hotspot.portal.partials.access', ['access' => $access])
        <a class="btn ghost" href="{{ $backUrl }}">Back to packages</a>
    </div>
@endsection
