@extends('hotspot.portal.layout')

@php($state = $status->value)

@section('heading', match ($state) {
    'pending' => 'Confirm on your phone',
    'confirmed' => 'Payment received',
    default => 'Payment not completed',
})

@section('content')
    <div class="card">
        @if ($state === 'pending')
            <div class="center" id="pending" data-status-url="{{ $statusUrl }}" data-self-url="{{ $selfUrl }}"
                 data-interval="{{ $pollSeconds }}" data-timeout="{{ $pollTimeout }}">
                <div class="spinner" aria-hidden="true"></div>
                <h2>{{ $amount }}@if ($packageName) for {{ $packageName }}@endif</h2>
                <p class="hint">Enter your PIN on the prompt sent to <strong>{{ $phone }}</strong>. This page updates by itself.</p>
                <p class="hint" id="pending-status" role="status">Waiting for your payment&hellip;</p>
                <a class="btn ghost" href="{{ $selfUrl }}">Check now</a>
            </div>
        @elseif ($state === 'confirmed')
            <div class="center">
                <div class="badge" aria-hidden="true">&#10003;</div>
                <h2>{{ $packageName ?? 'Your package' }} is ready</h2>
            </div>
            @if ($access)
                @include('hotspot.portal.partials.access', ['access' => $access])
            @else
                <p class="notice">We received your payment but could not start your access. Please contact support.</p>
            @endif
        @else
            <div class="center">
                <div class="badge bad" aria-hidden="true">!</div>
                <h2>We could not complete this payment</h2>
                <p class="hint">{{ $failure ?: 'The payment was cancelled or reversed.' }}</p>
            </div>
            <a class="btn" href="{{ $backUrl }}">Try again</a>
        @endif

        @if ($state === 'confirmed' || $state === 'pending')
            <a class="btn ghost" href="{{ $backUrl }}">Back to packages</a>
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
                        if (response.status === 404 || response.status === 403) { window.location.reload(); return null; }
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
