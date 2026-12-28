<form method="POST" action="{{ $action }}" data-once>
    @csrf
    <input type="hidden" name="submission_token" value="{{ $token }}">
    @if ($errors->has('payment') || $errors->has('submission_token'))
        <div class="notice bad" role="alert">{{ $errors->first('payment') ?: $errors->first('submission_token') }}</div>
    @endif
    <label class="field" for="payer_phone">Mobile money number</label>
    <input id="payer_phone" name="payer_phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="40" required
           value="{{ is_string(old('payer_phone')) ? old('payer_phone') : $subscriber->phone }}">
    <p class="help">You will get a prompt on this phone to approve the payment.</p>
    @include('portal.partials.error', ['field' => 'payer_phone'])
    @include('portal.partials.terms')
    <button class="btn" type="submit">{{ $button }}</button>
</form>
