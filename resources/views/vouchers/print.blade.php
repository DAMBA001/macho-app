@use('App\Services\Vouchers\VoucherPackages')
@php
    $package = $batch->package;
    $brand = $account->brandColor() ?? '#0f172a';
    $details = $package ? array_filter([
        VoucherPackages::duration($package),
        VoucherPackages::speed($package->download_kbps),
        VoucherPackages::data($package->data_cap_bytes),
    ]) : [];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $batch->name }} · {{ $account->displayName() }}</title>
    <style>
        @page { size: A4; margin: 10mm; }
        * { box-sizing: border-box; }
        body { margin: 0; padding: 24px; font-family: system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; color: #0f172a; background: #f1f5f9; }
        .toolbar { max-width: 190mm; margin: 0 auto 16px; display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; }
        .toolbar h1 { font-size: 18px; margin: 0; }
        .toolbar p { margin: 4px 0 0; font-size: 13px; color: #475569; }
        .toolbar a, .toolbar button { font: inherit; font-size: 14px; font-weight: 600; padding: 8px 14px; border-radius: 6px; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; text-decoration: none; cursor: pointer; }
        .toolbar button { background: #0f172a; border-color: #0f172a; color: #fff; }
        .sheet { max-width: 190mm; margin: 0 auto; background: #fff; padding: 6mm; display: grid; grid-template-columns: repeat(3, 1fr); gap: 0; }
        .voucher { border: 1px dashed #94a3b8; padding: 4mm; break-inside: avoid; page-break-inside: avoid; display: flex; flex-direction: column; gap: 1.5mm; min-height: 52mm; }
        .brand { display: flex; align-items: center; gap: 2mm; border-bottom: 2px solid {{ $brand }}; padding-bottom: 1.5mm; font-weight: 800; font-size: 12px; }
        .brand img { max-height: 8mm; max-width: 16mm; object-fit: contain; }
        .package { font-weight: 700; font-size: 12px; }
        .meta { font-size: 10px; color: #334155; }
        .code { margin: auto 0; padding: 2mm 1mm; border: 1.5px solid {{ $brand }}; border-radius: 4px; text-align: center; font-family: ui-monospace, "SFMono-Regular", Menlo, Consolas, monospace; font-weight: 700; font-size: 15px; letter-spacing: 0.08em; overflow-wrap: anywhere; }
        .code.long { font-size: 11px; letter-spacing: 0.02em; }
        .row { display: flex; justify-content: space-between; gap: 2mm; font-size: 10px; }
        .price { font-weight: 700; }
        .terms { max-width: 190mm; margin: 12px auto 0; background: #fff; padding: 4mm; font-size: 9px; color: #334155; white-space: pre-line; overflow-wrap: anywhere; }
        .empty { max-width: 190mm; margin: 0 auto; background: #fff; padding: 24px; text-align: center; }
        @media screen and (max-width: 640px) { .sheet { grid-template-columns: 1fr; } body { padding: 12px; } }
        @media print {
            body { padding: 0; background: #fff; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .toolbar { display: none; }
            .sheet { max-width: none; padding: 0; }
            .terms { max-width: none; margin-top: 4mm; padding: 0; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <div>
            <h1>{{ $batch->name }}</h1>
            <p>{{ $vouchers->count() }} unused {{ \Illuminate\Support\Str::plural('voucher', $vouchers->count()) }} ready to print.</p>
        </div>
        <div>
            <a href="{{ route('vouchers.batches.show', $batch) }}">Back to batch</a>
            @if ($vouchers->isNotEmpty())
                <button type="button" onclick="window.print()">Print</button>
            @endif
        </div>
    </div>

    @if ($vouchers->isEmpty())
        <div class="empty">This batch has no unused vouchers to print.</div>
    @else
        <main class="sheet">
            @foreach ($vouchers as $voucher)
                <article class="voucher">
                    <div class="brand">
                        @if ($logo = $account->logoUrl())
                            <img src="{{ $logo }}" alt="">
                        @endif
                        <span>{{ $account->displayName() }}</span>
                    </div>
                    <div class="package">{{ $package?->name }}</div>
                    @if ($details)
                        <div class="meta">{{ implode(' · ', $details) }}</div>
                    @endif
                    <div class="code{{ strlen($voucher->code) > 14 ? ' long' : '' }}">{{ $voucher->code }}</div>
                    <div class="row">
                        <span class="price">{{ $batch->unitPrice()->format() }}</span>
                        <span>{{ $voucher->expires_at ? 'Use by '.$voucher->expires_at->setTimezone($timezone)->format('j M Y') : 'No expiry' }}</span>
                    </div>
                    @if (filled($account->support_phone))
                        <div class="meta">Support: {{ $account->support_phone }}</div>
                    @endif
                </article>
            @endforeach
        </main>

        @if (filled($account->terms))
            <section class="terms"><strong>Terms</strong>
{{ $account->terms }}</section>
        @endif
    @endif
</body>
</html>
