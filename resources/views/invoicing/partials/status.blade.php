@php
    $tone = match ($invoice->status) {
        \App\Enums\InvoiceStatus::Paid => 'success',
        \App\Enums\InvoiceStatus::Pending => 'pending',
        \App\Enums\InvoiceStatus::Partial => 'warning',
        \App\Enums\InvoiceStatus::Overdue => 'failed',
        \App\Enums\InvoiceStatus::Cancelled => 'unknown',
    };
@endphp
<x-ui.status-badge :status="$tone">{{ ucfirst($invoice->status->value) }}</x-ui.status-badge>
