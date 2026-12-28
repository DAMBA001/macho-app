@php
    $tone = match ($ticket->status) {
        \App\Enums\TicketStatus::Open => 'pending',
        \App\Enums\TicketStatus::InProgress => 'warning',
        \App\Enums\TicketStatus::Waiting => 'unknown',
        \App\Enums\TicketStatus::Resolved => 'resolved',
        \App\Enums\TicketStatus::Closed => 'unknown',
    };
@endphp
<x-ui.status-badge :status="$tone">{{ ucfirst(str_replace('_', ' ', $ticket->status->value)) }}</x-ui.status-badge>
