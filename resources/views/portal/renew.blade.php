@extends('portal.layout')
@use('App\Services\Portal\PortalFormat', 'F')
@section('title', 'Renew')
@section('content')
    <h1>Renew your service</h1>
    <p class="lead">{{ $subscriber->expires_at ? ($subscriber->expires_at->isPast() ? 'Expired ' : 'Expires ').F::date($subscriber->expires_at, $portal->timezone()) : 'Your service has no expiry date.' }}</p>

    <div class="grid two">
        <section class="card">
            <h2>{{ $package?->name ?? 'Your package' }}</h2>
            @if ($offer)
                <p class="big">{{ $offer['amount']->format() }}</p>
                <p class="lead">
                    @if ($offer['invoice'])
                        Balance of renewal invoice <a href="{{ $portal->url('invoices.show', ['invoice' => $offer['invoice']->id]) }}">{{ $offer['invoice']->number }}</a>
                    @else
                        Adds {{ F::duration($offer['package']) }} to your service.
                    @endif
                </p>
                @include('portal.partials.pay-form', ['action' => $portal->url('renew.store'), 'button' => 'Pay '.$offer['amount']->format()])
            @else
                @if ($errors->has('payment') || $errors->has('payer_phone'))
                    <div class="notice bad" role="alert">{{ $errors->first('payment') ?: $errors->first('payer_phone') }}</div>
                @endif
                <p class="muted">Your package cannot be renewed online right now. Redeem a voucher or contact support.</p>
            @endif
        </section>

        <section class="card">
            <h2>Redeem a voucher</h2>
            <form method="POST" action="{{ $portal->url('voucher') }}" data-once>
                @csrf
                <label class="field" for="code">Voucher code</label>
                <input id="code" name="code" type="text" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="64" required>
                @include('portal.partials.error', ['field' => 'code'])
                <button class="btn" type="submit">Redeem voucher</button>
            </form>
        </section>
    </div>
@endsection
