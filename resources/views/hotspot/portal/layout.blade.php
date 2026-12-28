<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <meta name="theme-color" content="{{ $theme['color'] }}">
    <title>{{ $theme['name'] }} Wi-Fi</title>
    <link rel="icon" href="data:,">
    <style nonce="{{ $nonce }}">
        :root { --brand: {{ $theme['color'] }}; --on-brand: {{ $theme['contrast'] }}; --ink: #172033; --muted: #5b6578; --line: #e3e7ee; --paper: #f4f6f9; }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--paper); color: var(--ink); font: 16px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; -webkit-text-size-adjust: 100%; }
        .shell { max-width: 30rem; margin: 0 auto; min-height: 100vh; display: flex; flex-direction: column; }
        .hero { background: var(--brand); color: var(--on-brand); padding: 1.5rem 1.25rem 3.25rem; position: relative; overflow: hidden; }
        .hero::after { content: ""; position: absolute; right: -3.5rem; top: -3.5rem; width: 11rem; height: 11rem; border-radius: 50%; border: 1.6rem solid currentColor; opacity: .08; }
        .brand { display: flex; align-items: center; gap: .75rem; position: relative; z-index: 1; }
        .logo { width: 2.75rem; height: 2.75rem; border-radius: .8rem; background: #fff; object-fit: contain; padding: .2rem; flex: none; }
        .mark { width: 2.75rem; height: 2.75rem; border-radius: .8rem; display: grid; place-items: center; font-weight: 800; font-size: 1.25rem; border: 2px solid currentColor; flex: none; }
        .brand strong { font-size: 1.15rem; overflow-wrap: anywhere; }
        .hero h1 { margin: 1.1rem 0 0; font-size: 1.6rem; line-height: 1.2; letter-spacing: -.02em; position: relative; z-index: 1; }
        .hero p { margin: .35rem 0 0; opacity: .9; position: relative; z-index: 1; }
        main { padding: 0 1rem 1.5rem; margin-top: -2rem; position: relative; flex: 1; }
        .card { background: #fff; border-radius: 1.1rem; padding: 1.1rem; box-shadow: 0 10px 30px -18px rgba(23, 32, 51, .35); margin-bottom: 1rem; }
        h2 { font-size: 1.1rem; margin: 0 0 .25rem; }
        .hint { color: var(--muted); font-size: .9rem; margin: 0 0 1rem; }
        .tabs { display: flex; gap: .25rem; background: var(--paper); padding: .25rem; border-radius: .8rem; margin-bottom: 1.1rem; }
        .tabs a { flex: 1; text-align: center; padding: .55rem .25rem; border-radius: .6rem; color: var(--muted); text-decoration: none; font-weight: 600; font-size: .92rem; }
        .tabs a[aria-current="page"] { background: #fff; color: var(--ink); box-shadow: 0 1px 3px rgba(23, 32, 51, .15); }
        fieldset { border: 0; margin: 0; padding: 0; min-width: 0; }
        legend { font-weight: 700; margin-bottom: .6rem; padding: 0; }
        .plan { display: block; position: relative; margin-bottom: .6rem; cursor: pointer; }
        .plan input { position: absolute; opacity: 0; }
        .plan-body { display: block; border: 2px solid var(--line); border-radius: .9rem; padding: .8rem .9rem; }
        .plan input:checked + .plan-body { border-color: var(--brand); box-shadow: inset 0 0 0 1px var(--brand); background: #fafbff; }
        .plan input:focus-visible + .plan-body { outline: 3px solid var(--ink); outline-offset: 2px; }
        .plan-top { display: flex; justify-content: space-between; gap: .75rem; align-items: baseline; }
        .plan-name { font-weight: 700; overflow-wrap: anywhere; }
        .price { font-weight: 800; white-space: nowrap; }
        .facts { display: flex; flex-wrap: wrap; gap: .35rem; margin-top: .5rem; }
        .facts span { background: var(--paper); color: #3d475a; border-radius: 999px; padding: .15rem .55rem; font-size: .8rem; }
        .desc { display: block; color: var(--muted); font-size: .85rem; margin-top: .4rem; overflow-wrap: anywhere; }
        label.field { display: block; font-weight: 600; font-size: .92rem; margin: 1rem 0 .35rem; }
        input[type=text], input[type=tel], input[type=password] { width: 100%; font: inherit; padding: .75rem .85rem; border: 1.5px solid #cfd5df; border-radius: .7rem; background: #fff; color: var(--ink); }
        input:focus { outline: 2px solid var(--brand); outline-offset: 1px; }
        .btn { display: block; width: 100%; margin-top: 1.1rem; padding: .9rem 1rem; border: 0; border-radius: .8rem; background: var(--brand); color: var(--on-brand); font: inherit; font-weight: 700; text-align: center; text-decoration: none; cursor: pointer; }
        .btn:disabled { opacity: .6; cursor: default; }
        .btn.ghost { background: transparent; color: var(--ink); border: 1.5px solid #cfd5df; margin-top: .6rem; }
        .error { color: #b42318; font-size: .88rem; margin: .4rem 0 0; }
        .notice { border-radius: .8rem; padding: .75rem .9rem; margin-bottom: 1rem; font-size: .92rem; background: #fff4e5; color: #7a4100; }
        .notice.info { background: #eef4ff; color: #1d3f8f; }
        .notice a { color: inherit; font-weight: 700; }
        details.terms { margin-top: 1rem; border: 1px solid var(--line); border-radius: .7rem; padding: .6rem .8rem; }
        details.terms summary { cursor: pointer; font-weight: 600; font-size: .92rem; }
        .terms-text { white-space: pre-wrap; overflow-wrap: anywhere; max-height: 12rem; overflow: auto; font-size: .85rem; color: var(--muted); margin-top: .5rem; }
        .check { display: flex; gap: .6rem; align-items: flex-start; margin-top: .8rem; font-size: .92rem; }
        .check input { width: 1.2rem; height: 1.2rem; margin: .1rem 0 0; accent-color: var(--brand); flex: none; }
        dl.creds { margin: 1rem 0 0; background: var(--paper); border-radius: .8rem; padding: .8rem 1rem; }
        dl.creds dt { color: var(--muted); font-size: .8rem; }
        dl.creds dd { margin: 0 0 .6rem; font: 700 1.15rem/1.3 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; overflow-wrap: anywhere; user-select: all; }
        dl.creds dd:last-child { margin-bottom: 0; }
        [data-expires], #router-login-status { margin: .8rem 0 0; }
        .center { text-align: center; }
        .spinner { width: 2.5rem; height: 2.5rem; margin: .5rem auto 1rem; border-radius: 50%; border: 4px solid var(--line); border-top-color: var(--brand); animation: spin 1s linear infinite; }
        @keyframes spin { to { transform: rotate(360deg); } }
        @media (prefers-reduced-motion: reduce) { .spinner { animation: none; } }
        .badge { width: 2.75rem; height: 2.75rem; margin: 0 auto .75rem; border-radius: 50%; display: grid; place-items: center; font-size: 1.4rem; font-weight: 800; background: #e6f6ec; color: #17703a; }
        .badge.bad { background: #fdecea; color: #b42318; }
        .empty { text-align: center; color: var(--muted); padding: 1rem 0; }
        footer { text-align: center; color: var(--muted); font-size: .85rem; padding: 0 1rem 1.5rem; }
        footer a { color: var(--ink); font-weight: 600; }
        [hidden] { display: none !important; }
    </style>
</head>
<body>
<div class="shell">
    <header class="hero">
        <div class="brand">
            @if ($theme['hasLogo'] && $logoUrl)
                <img class="logo" src="{{ $logoUrl }}" alt="" width="44" height="44">
            @else
                <span class="mark" aria-hidden="true">{{ $theme['initial'] }}</span>
            @endif
            <strong>{{ $theme['name'] }}</strong>
        </div>
        <h1>@yield('heading')</h1>
        @hasSection('subheading')
            <p>@yield('subheading')</p>
        @endif
    </header>
    <main>
        @yield('content')
    </main>
    @if ($theme['supportPhone'] || $theme['supportEmail'])
        <footer>
            Need help?
            @if ($theme['supportPhone'])
                <a href="tel:{{ $theme['supportPhone'] }}">{{ $theme['supportPhone'] }}</a>
            @endif
            @if ($theme['supportPhone'] && $theme['supportEmail']) &middot; @endif
            @if ($theme['supportEmail'])
                <a href="mailto:{{ $theme['supportEmail'] }}">{{ $theme['supportEmail'] }}</a>
            @endif
        </footer>
    @endif
</div>
@stack('scripts')
</body>
</html>
