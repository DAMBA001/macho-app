@php
    $state = $payment->status->value;
    $href = $state === 'confirmed' ? $portal->url('receipts.show', ['payment' => $payment->id]) : $portal->url('payments.show', ['payment' => $payment->id]);
    $tone = match ($state) { 'confirmed' => 'good', 'pending' => 'warn', default => 'bad' };
@endphp
<li>
    <a class="row" href="{{ $href }}">
        <span>
            <strong>{{ $payment->package?->name ?? \App\Services\Portal\PortalFormat::label($payment->purpose) }}</strong>
            <span class="muted">{{ \App\Services\Portal\PortalFormat::date($payment->confirmed_at ?? $payment->created_at, $portal->timezone()) }}</span>
        </span>
        <span class="end">
            <strong>{{ $payment->amount()->format() }}</strong>
            <span class="pill {{ $tone }}">{{ \App\Services\Portal\PortalFormat::label($payment->status) }}</span>
        </span>
    </a>
</li>
