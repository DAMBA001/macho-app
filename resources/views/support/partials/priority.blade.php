@php
    $tone = match ($ticket->priority) {
        \App\Enums\TicketPriority::Urgent => 'critical',
        \App\Enums\TicketPriority::High => 'warning',
        default => 'unknown',
    };
@endphp
<x-ui.status-badge :status="$tone">{{ ucfirst($ticket->priority->value) }}</x-ui.status-badge>
