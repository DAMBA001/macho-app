@php
    $voucherStatus = $voucher->effectiveStatus();
    $tone = match ($voucherStatus) {
        \App\Enums\VoucherStatus::Unused => 'success',
        \App\Enums\VoucherStatus::Redeemed => 'unknown',
        \App\Enums\VoucherStatus::Expired => 'warning',
        \App\Enums\VoucherStatus::Void => 'failed',
    };
@endphp
<x-ui.status-badge :status="$tone">{{ ucfirst($voucherStatus->value) }}</x-ui.status-badge>
