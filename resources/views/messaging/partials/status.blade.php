@php
    $tone = match ($message->status) {
        \App\Enums\MessageStatus::Delivered => 'success',
        \App\Enums\MessageStatus::Sent => 'sent',
        \App\Enums\MessageStatus::Queued => 'pending',
        \App\Enums\MessageStatus::Failed => 'failed',
    };
@endphp
<span class="inline-flex flex-wrap items-center gap-1">
    <x-ui.status-badge :status="$tone">{{ ucfirst($message->status->value) }}</x-ui.status-badge>
    @if ($message->isSimulated())
        <x-ui.status-badge status="warning">Simulated</x-ui.status-badge>
    @endif
</span>
