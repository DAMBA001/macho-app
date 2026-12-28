@php
    $signedIn = $subscriber !== null && ! ($bare ?? false);
    $nav = $signedIn ? array_values(array_filter([
        ['home', 'Home', ['portal.home'], 'M3 11l9-8 9 8v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z'],
        ['renew', 'Renew', ['portal.renew', 'portal.payments.*'], 'M20 12a8 8 0 1 1-2.3-5.7M20 4v5h-5'],
        ['usage', 'Usage', ['portal.usage'], 'M4 20V10M10 20V4M16 20v-7M22 20H2'],
        ['billing', 'Billing', ['portal.billing', 'portal.invoices.*', 'portal.receipts.*'], 'M6 3h12v18l-3-2-3 2-3-2-3 2zM9 8h6M9 12h6'],
        $ticketsEnabled ? ['tickets.index', 'Support', ['portal.tickets.*'], 'M4 5h16v11H9l-5 4z'] : null,
        ['profile', 'Profile', ['portal.profile'], 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 21a8 8 0 0 1 16 0'],
    ])) : [];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="{{ $theme['color'] }}">
    <title>@yield('title', 'Customer portal') · {{ $theme['name'] }}</title>
    <link rel="icon" href="data:,">
    <style nonce="{{ $nonce }}">
        :root { --brand: {{ $theme['color'] }}; --on-brand: {{ $theme['contrast'] }}; --ink: #172033; --muted: #5b6578; --line: #e3e7ee; --paper: #f3f5f8; }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--paper); color: var(--ink); font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; -webkit-text-size-adjust: 100%; }
        a { color: var(--ink); }
        .top { background: var(--brand); color: var(--on-brand); }
        .top-inner { max-width: 60rem; margin: 0 auto; padding: .85rem 1rem; display: flex; align-items: center; gap: .75rem; }
        .brand { display: flex; align-items: center; gap: .65rem; color: inherit; text-decoration: none; min-width: 0; flex: 1; }
        .brand strong { font-size: 1.05rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .logo { width: 2.25rem; height: 2.25rem; border-radius: .6rem; background: #fff; object-fit: contain; padding: .15rem; flex: none; }
        .mark { width: 2.25rem; height: 2.25rem; border-radius: .6rem; display: grid; place-items: center; font-weight: 800; border: 2px solid currentColor; flex: none; }
        .signout { background: transparent; color: inherit; border: 1.5px solid currentColor; border-radius: .6rem; padding: .4rem .75rem; font: inherit; font-size: .85rem; font-weight: 600; cursor: pointer; white-space: nowrap; }
        .nav { position: fixed; left: 0; right: 0; bottom: 0; z-index: 10; display: flex; background: #fff; border-top: 1px solid var(--line); padding-bottom: env(safe-area-inset-bottom); }
        .nav a { flex: 1; min-width: 0; display: flex; flex-direction: column; align-items: center; gap: .15rem; padding: .5rem .1rem; color: var(--muted); text-decoration: none; font-size: .7rem; font-weight: 600; }
        .nav svg { width: 1.35rem; height: 1.35rem; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
        .nav a[aria-current="page"] { color: var(--ink); box-shadow: inset 0 3px 0 var(--brand); }
        .page { max-width: 60rem; margin: 0 auto; padding: 1.1rem 1rem 1.5rem; }
        .page.narrow { max-width: 28rem; }
        h1 { font-size: 1.4rem; line-height: 1.25; margin: 0 0 .25rem; letter-spacing: -.01em; overflow-wrap: anywhere; }
        .lead { color: var(--muted); margin: 0 0 1rem; font-size: .95rem; overflow-wrap: anywhere; }
        h2 { font-size: 1.05rem; margin: 0 0 .75rem; }
        .grid { display: grid; gap: 1rem; }
        .card { background: #fff; border: 1px solid var(--line); border-radius: 1rem; padding: 1.1rem; min-width: 0; }
        .card + .card { margin-top: 1rem; }
        .grid > .card + .card { margin-top: 0; }
        .card-head { display: flex; justify-content: space-between; align-items: baseline; gap: .75rem; margin-bottom: .75rem; }
        .card-head h2 { margin: 0; }
        .card-head a { font-size: .9rem; font-weight: 600; white-space: nowrap; }
        .status { display: flex; align-items: center; gap: .75rem; }
        .dot { width: .8rem; height: .8rem; border-radius: 50%; background: #94a3b8; flex: none; }
        .dot.on { background: #16a34a; box-shadow: 0 0 0 4px #dcfce7; }
        .status strong { display: block; font-size: 1.15rem; }
        .muted { color: var(--muted); font-size: .9rem; }
        .big { font-size: 1.6rem; font-weight: 800; letter-spacing: -.02em; margin: 0; overflow-wrap: anywhere; }
        dl.facts { margin: 0; }
        dl.facts div { display: flex; justify-content: space-between; gap: 1rem; padding: .55rem 0; border-top: 1px solid var(--line); }
        dl.facts div:first-child { border-top: 0; padding-top: 0; }
        dl.facts dt { color: var(--muted); flex: none; }
        dl.facts dd { margin: 0; font-weight: 600; text-align: right; overflow-wrap: anywhere; min-width: 0; }
        .list { list-style: none; margin: 0; padding: 0; }
        .list li { border-top: 1px solid var(--line); }
        .list li:first-child { border-top: 0; }
        .row { display: flex; justify-content: space-between; align-items: center; gap: .75rem; padding: .75rem 0; text-decoration: none; color: inherit; }
        .row > span { min-width: 0; }
        .row strong { display: block; overflow-wrap: anywhere; font-weight: 600; }
        .row .end { text-align: right; flex: none; max-width: 55%; }
        .pill { display: inline-block; border-radius: 999px; padding: .1rem .55rem; font-size: .75rem; font-weight: 700; background: #eef1f5; color: #3d475a; white-space: nowrap; }
        .pill.good { background: #e6f6ec; color: #17703a; }
        .pill.warn { background: #fff4e5; color: #8a4b00; }
        .pill.bad { background: #fdecea; color: #b42318; }
        label.field { display: block; font-weight: 600; font-size: .92rem; margin: 1rem 0 .35rem; }
        form label.field:first-of-type { margin-top: 0; }
        input[type=text], input[type=tel], input[type=email], input[type=password], select, textarea { width: 100%; font: inherit; padding: .75rem .85rem; border: 1.5px solid #cfd5df; border-radius: .7rem; background: #fff; color: var(--ink); }
        textarea { min-height: 7rem; resize: vertical; }
        input:focus, select:focus, textarea:focus { outline: 2px solid var(--brand); outline-offset: 1px; }
        input[readonly] { background: var(--paper); color: var(--muted); }
        .help { color: var(--muted); font-size: .85rem; margin: .35rem 0 0; }
        .error { color: #b42318; font-size: .88rem; margin: .4rem 0 0; }
        .btn { display: block; width: 100%; margin-top: 1rem; padding: .85rem 1rem; border: 0; border-radius: .75rem; background: var(--brand); color: var(--on-brand); font: inherit; font-weight: 700; text-align: center; text-decoration: none; cursor: pointer; }
        .btn:disabled { opacity: .6; cursor: default; }
        .btn.flush { margin: 0 0 1rem; }
        .btn.ghost { background: #fff; color: var(--ink); border: 1.5px solid #cfd5df; margin-top: .6rem; }
        .notice { border-radius: .8rem; padding: .75rem .9rem; margin-bottom: 1rem; font-size: .93rem; background: #e6f6ec; color: #14532d; overflow-wrap: anywhere; }
        .notice.bad { background: #fdecea; color: #8f1d14; }
        .notice.warn { background: #fff4e5; color: #7a4100; }
        .notice a { color: inherit; font-weight: 700; }
        .empty { text-align: center; color: var(--muted); padding: .75rem 0; margin: 0; }
        .back { display: inline-block; margin-bottom: .6rem; font-size: .9rem; font-weight: 600; }
        .text { white-space: pre-wrap; overflow-wrap: anywhere; margin: 0; }
        details.terms { margin-top: 1rem; border: 1px solid var(--line); border-radius: .7rem; padding: .6rem .8rem; }
        details.terms summary { cursor: pointer; font-weight: 600; font-size: .92rem; }
        .terms-text { white-space: pre-wrap; overflow-wrap: anywhere; max-height: 12rem; overflow: auto; font-size: .85rem; color: var(--muted); margin-top: .5rem; }
        .thread { list-style: none; margin: 0 0 1rem; padding: 0; display: grid; gap: .75rem; }
        .bubble { background: #fff; border: 1px solid var(--line); border-radius: 1rem; padding: .8rem 1rem; max-width: 92%; }
        .bubble.mine { margin-left: auto; background: #eef2f7; border-color: #dfe5ee; }
        .bubble header { display: flex; justify-content: space-between; gap: .75rem; font-size: .8rem; color: var(--muted); margin-bottom: .3rem; }
        .bubble header strong { color: var(--ink); }
        .pager { display: flex; justify-content: space-between; gap: 1rem; margin-top: .75rem; font-size: .9rem; font-weight: 600; }
        .center { text-align: center; }
        .spinner { width: 2.5rem; height: 2.5rem; margin: .5rem auto 1rem; border-radius: 50%; border: 4px solid var(--line); border-top-color: var(--brand); animation: spin 1s linear infinite; }
        @keyframes spin { to { transform: rotate(360deg); } }
        @media (prefers-reduced-motion: reduce) { .spinner { animation: none; } }
        .badge { width: 2.75rem; height: 2.75rem; margin: 0 auto .75rem; border-radius: 50%; display: grid; place-items: center; font-size: 1.4rem; font-weight: 800; background: #e6f6ec; color: #17703a; }
        .badge.bad { background: #fdecea; color: #b42318; }
        footer { max-width: 60rem; margin: 0 auto; text-align: center; color: var(--muted); font-size: .85rem; padding: 0 1rem 1.5rem; overflow-wrap: anywhere; }
        footer a { font-weight: 600; }
        .has-nav footer { padding-bottom: calc(5.5rem + env(safe-area-inset-bottom)); }
        @media (min-width: 760px) {
            .nav { position: static; justify-content: center; border-top: 0; border-bottom: 1px solid var(--line); padding: 0 1rem; }
            .nav a { flex: none; flex-direction: row; gap: .45rem; padding: .8rem 1rem; font-size: .92rem; }
            .nav svg { width: 1.1rem; height: 1.1rem; }
            .nav a[aria-current="page"] { box-shadow: inset 0 -3px 0 var(--brand); }
            .grid.two { grid-template-columns: 1fr 1fr; align-items: start; }
            .page { padding: 1.75rem 1rem; }
            .has-nav footer { padding-bottom: 1.5rem; }
        }
    </style>
</head>
<body class="{{ $signedIn ? 'has-nav' : '' }}">
<header class="top">
    <div class="top-inner">
        <a class="brand" href="{{ $portal->url($signedIn ? 'home' : 'login') }}">
            @if ($theme['hasLogo'] && $logoUrl)
                <img class="logo" src="{{ $logoUrl }}" alt="">
            @else
                <span class="mark" aria-hidden="true">{{ $theme['initial'] }}</span>
            @endif
            <strong>{{ $theme['name'] }}</strong>
        </a>
        @if ($signedIn)
            <form method="POST" action="{{ $portal->url('logout') }}">
                @csrf
                <button class="signout" type="submit">Sign out</button>
            </form>
        @endif
    </div>
</header>
@if ($signedIn)
    <nav class="nav" aria-label="Customer portal">
        @foreach ($nav as [$route, $label, $match, $icon])
            <a href="{{ $portal->url($route) }}" @if (request()->routeIs(...$match)) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $icon }}"/></svg>
                {{ $label }}
            </a>
        @endforeach
    </nav>
@endif
<main class="page @yield('width')">
    @if (session('portal_status'))
        <div class="notice" role="status">{{ session('portal_status') }}</div>
    @endif
    @yield('content')
</main>
<footer>
    @if ($theme['supportPhone'] || $theme['supportEmail'])
        <p>Need help?
            @if ($theme['supportPhone'])<a href="tel:{{ $theme['supportPhone'] }}">{{ $theme['supportPhone'] }}</a>@endif
            @if ($theme['supportPhone'] && $theme['supportEmail']) · @endif
            @if ($theme['supportEmail'])<a href="mailto:{{ $theme['supportEmail'] }}">{{ $theme['supportEmail'] }}</a>@endif
        </p>
    @endif
</footer>
<script nonce="{{ $nonce }}">
    document.querySelectorAll('form[data-once]').forEach(function (form) {
        form.addEventListener('submit', function () {
            var button = form.querySelector('button[type=submit]');
            if (button) { button.disabled = true; }
        });
    });
    window.addEventListener('pageshow', function () {
        document.querySelectorAll('form[data-once] button[type=submit]').forEach(function (button) { button.disabled = false; });
    });
</script>
@stack('scripts')
</body>
</html>
