@if (! $access['active'])
    <p class="notice">This access is no longer active. Buy a new package to get online.</p>
@else
    @if ($access['reveal'])
        <p class="hint">Keep these details to reconnect later.</p>
        <dl class="creds">
            <dt>Username</dt>
            <dd data-credential="username">{{ $access['username'] }}</dd>
            <dt>Password</dt>
            <dd data-credential="password">{{ $access['password'] }}</dd>
        </dl>
    @else
        <p class="hint">Signed in as <strong>{{ $access['username'] }}</strong>.</p>
    @endif

    @if ($access['expires'])
        <p class="hint" data-expires>Access until {{ $access['expires'] }} ({{ $access['timezone'] }}).</p>
    @endif

    @if ($access['loginUrl'])
        <form id="router-login" method="POST" action="{{ $access['loginUrl'] }}" data-delay="{{ $access['reveal'] ? $access['delay'] : 0 }}">
            <input type="hidden" name="username" value="{{ $access['username'] }}">
            <input type="hidden" name="password" value="{{ $access['password'] }}">
            <p class="hint" id="router-login-status" role="status" hidden></p>
            <button class="btn" type="submit">Connect now</button>
            <button class="btn ghost" type="button" id="router-login-wait" hidden>Wait, let me save these</button>
        </form>

        @push('scripts')
        <script nonce="{{ $nonce }}">
            (function () {
                var form = document.getElementById('router-login');
                var status = document.getElementById('router-login-status');
                var wait = document.getElementById('router-login-wait');
                var left = parseInt(form.getAttribute('data-delay'), 10) || 0;
                var timer = null;
                status.hidden = false;
                function tick() {
                    if (left <= 0) {
                        clearInterval(timer);
                        wait.hidden = true;
                        status.textContent = 'Connecting you to the Wi-Fi…';
                        form.submit();
                        return;
                    }
                    status.textContent = 'Connecting you in ' + left + ' seconds.';
                    left -= 1;
                }
                if (left > 0) {
                    wait.hidden = false;
                    timer = setInterval(tick, 1000);
                }
                wait.addEventListener('click', function () {
                    clearInterval(timer);
                    wait.hidden = true;
                    status.textContent = 'Tap Connect now when you are ready.';
                });
                tick();
            })();
        </script>
        @endpush
    @else
        <p class="notice">To connect, join this Wi-Fi network and open the sign-in page that appears, then log in with your username and password.</p>
    @endif
@endif
