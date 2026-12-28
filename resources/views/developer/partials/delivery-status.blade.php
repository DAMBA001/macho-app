@php
    $tone = match ($status) {
        'delivered' => 'success',
        'failed' => 'failed',
        'pending', 'retrying' => 'pending',
        default => 'unknown',
    };
@endphp
<x-ui.status-badge :status="$tone">{{ ucfirst($status) }}</x-ui.status-badge>
