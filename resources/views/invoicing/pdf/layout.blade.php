<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} {{ $number }}</title>
    <style>
        @page { margin: 36px 40px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10.5px; color: #1e293b; line-height: 1.45; }
        table { width: 100%; border-collapse: collapse; }
        .bar { height: 6px; background: {{ $brand['color'] }}; margin-bottom: 20px; }
        .brand { font-size: 16px; font-weight: bold; color: #0f172a; }
        .muted { color: #64748b; }
        .label { font-size: 8.5px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; color: #64748b; }
        .right { text-align: right; }
        .top td { vertical-align: top; }
        .section { margin-top: 22px; }
        .items th { text-align: left; font-size: 8.5px; text-transform: uppercase; letter-spacing: 0.5px; color: #475569; background: #f1f5f9; padding: 7px 8px; }
        .items td { padding: 8px; border-bottom: 1px solid #e2e8f0; vertical-align: top; word-wrap: break-word; }
        .items .right { text-align: right; white-space: nowrap; }
        .totals { width: 45%; margin-left: 55%; margin-top: 14px; }
        .totals td { padding: 4px 8px; }
        .totals .strong td { border-top: 1px solid #cbd5e1; font-weight: bold; font-size: 12px; color: #0f172a; padding-top: 7px; }
        .text { white-space: pre-line; word-wrap: break-word; }
        .terms { font-size: 8.5px; color: #475569; }
        .logo { max-height: 48px; max-width: 96px; }
        .brand-block { width: auto; }
        .brand-block .logo-cell { padding-right: 10px; vertical-align: top; width: 1%; }
    </style>
</head>
<body>
    <div class="bar"></div>
    <table class="top">
        <tr>
            <td>
                <table class="brand-block">
                    <tr>
                        @if ($brand['logo'])
                            <td class="logo-cell"><img src="{{ $brand['logo'] }}" class="logo" alt=""></td>
                        @endif
                        <td>
                            <div class="brand">{{ $brand['name'] }}</div>
                            @foreach ($brand['contact'] as $line)
                                <div class="muted">{{ $line }}</div>
                            @endforeach
                        </td>
                    </tr>
                </table>
            </td>
            <td class="right">
                <div class="label">{{ $title }}</div>
                <div class="brand">{{ $number }}</div>
                @isset($status)
                    <div class="muted">{{ $status }}</div>
                @endisset
            </td>
        </tr>
    </table>
    @yield('content')
</body>
</html>
