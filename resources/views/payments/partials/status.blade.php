@php
    $tone = match ($payment->status) {
        \App\Enums\PaymentStatus::Confirmed => 'success',
        \App\Enums\PaymentStatus::Pending => 'pending',
        \App\Enums\PaymentStatus::Failed => 'failed',
        default => 'unknown',
    };
@endphp
<span class="inline-flex flex-wrap items-center gap-1">
    <x-ui.status-badge :status="$tone">{{ ucfirst($payment->status->value) }}</x-ui.status-badge>
    @if ($payment->isSimulated())
        <x-ui.status-badge status="unknown" data-simulated>Simulated</x-ui.status-badge>
    @elseif ($payment->provider === 'iotec')
        <x-ui.status-badge status="unknown">Sandbox</x-ui.status-badge>
    @endif
</span>
