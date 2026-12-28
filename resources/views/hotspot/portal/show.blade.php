@extends('hotspot.portal.layout')

@section('heading', 'Get online in a minute')
@section('subheading', 'Pick a package and pay with mobile money.')

@section('content')
    @php
        $tabUrl = fn (string $name) => $urls['show'].(str_contains($urls['show'], '?') ? '&' : '?').'tab='.$name;
        $labels = ['buy' => 'Buy', 'login' => 'Log in'] + ($vouchers ? ['voucher' => 'Voucher'] : []);
        $chosen = old('package_id', count($packages) === 1 ? $packages[0]['id'] : null);
    @endphp

    <div class="card">
        @if ($routerError)
            <p class="notice" role="alert">The Wi-Fi network could not connect you. Please log in again.</p>
        @endif

        @if ($resumeUrl)
            <p class="notice info">You have a recent purchase. <a href="{{ $resumeUrl }}">Open it</a></p>
        @endif

        <nav class="tabs" aria-label="Ways to connect">
            @foreach ($labels as $name => $label)
                <a href="{{ $tabUrl($name) }}" data-tab="{{ $name }}" @if ($tab === $name) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>

        <section data-panel="buy" @if ($tab !== 'buy') hidden @endif>
            @if ($packages === [])
                <p class="empty">No packages are on sale here right now.</p>
            @else
                <form method="POST" action="{{ $urls['purchase'] }}" data-once>
                    @unless ($preview) @csrf @endunless
                    <fieldset @disabled($preview)>
                        <legend>Choose a package</legend>
                        @foreach ($packages as $package)
                            <label class="plan">
                                <input type="radio" name="package_id" value="{{ $package['id'] }}" required @checked((string) $chosen === (string) $package['id'])>
                                <span class="plan-body">
                                    <span class="plan-top">
                                        <span class="plan-name">{{ $package['name'] }}</span>
                                        <span class="price">{{ $package['price'] }}</span>
                                    </span>
                                    <span class="facts">
                                        <span>{{ $package['duration'] }}</span>
                                        <span>{{ $package['speed'] }}</span>
                                        <span>{{ $package['data'] }}</span>
                                    </span>
                                    @if ($package['description'])
                                        <span class="desc">{{ $package['description'] }}</span>
                                    @endif
                                </span>
                            </label>
                        @endforeach
                        @error('package_id') <p class="error" role="alert">{{ $message }}</p> @enderror

                        <label class="field" for="phone">Mobile money number</label>
                        <input id="phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="40" required
                               placeholder="07XX XXX XXX" value="{{ old('phone') }}">
                        @error('phone') <p class="error" role="alert">{{ $message }}</p> @enderror

                        @if ($terms !== null)
                            <details class="terms">
                                <summary>Read the terms of service</summary>
                                <div class="terms-text">{{ $terms }}</div>
                            </details>
                            <label class="check">
                                <input type="checkbox" name="terms" value="1" required @checked(old('terms'))>
                                <span>I accept the terms of service</span>
                            </label>
                            @error('terms') <p class="error" role="alert">{{ $message }}</p> @enderror
                        @endif

                        @error('purchase') <p class="error" role="alert">{{ $message }}</p> @enderror

                        <button class="btn" type="submit">Pay and connect</button>
                    </fieldset>
                </form>
            @endif
        </section>

        <section data-panel="login" @if ($tab !== 'login') hidden @endif>
            <h2>Already have an account?</h2>
            <p class="hint">Use the username and password you received.</p>
            <form method="POST" action="{{ $urls['login'] }}" data-once>
                @unless ($preview) @csrf @endunless
                <fieldset @disabled($preview)>
                    <label class="field" for="username">Username</label>
                    <input id="username" name="username" type="text" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="128" required value="{{ old('username') }}">
                    @error('username') <p class="error" role="alert">{{ $message }}</p> @enderror

                    <label class="field" for="password">Password</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" maxlength="128" required>
                    @error('password') <p class="error" role="alert">{{ $message }}</p> @enderror
                    @error('login') <p class="error" role="alert">{{ $message }}</p> @enderror

                    <button class="btn" type="submit">Connect</button>
                </fieldset>
            </form>
        </section>

        @if ($vouchers)
            <section data-panel="voucher" @if ($tab !== 'voucher') hidden @endif>
                <h2>Use a voucher</h2>
                <p class="hint">Enter the code printed on your voucher.</p>
                <form method="POST" action="{{ $urls['voucher'] }}" data-once>
                    @unless ($preview) @csrf @endunless
                    <fieldset @disabled($preview)>
                        <label class="field" for="code">Voucher code</label>
                        <input id="code" name="code" type="text" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="64" required>
                        @error('code') <p class="error" role="alert">{{ $message }}</p> @enderror

                        <button class="btn" type="submit">Redeem and connect</button>
                    </fieldset>
                </form>
            </section>
        @endif
    </div>
@endsection

@push('scripts')
<script nonce="{{ $nonce }}">
    (function () {
        var tabs = document.querySelectorAll('[data-tab]');
        var panels = document.querySelectorAll('[data-panel]');
        tabs.forEach(function (tab) {
            tab.addEventListener('click', function (event) {
                event.preventDefault();
                var name = tab.getAttribute('data-tab');
                tabs.forEach(function (other) {
                    if (other === tab) { other.setAttribute('aria-current', 'page'); } else { other.removeAttribute('aria-current'); }
                });
                panels.forEach(function (panel) { panel.hidden = panel.getAttribute('data-panel') !== name; });
            });
        });
        document.querySelectorAll('form[data-once]').forEach(function (form) {
            form.addEventListener('submit', function () {
                var button = form.querySelector('button[type=submit]');
                if (button) { setTimeout(function () { button.disabled = true; }, 0); }
            });
        });
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                document.querySelectorAll('form[data-once] button[type=submit]').forEach(function (button) { button.disabled = false; });
            }
        });
    })();
</script>
@endpush
