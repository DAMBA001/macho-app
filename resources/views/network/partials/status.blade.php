@php
    $state = $connection?->status?->value;
    $label = match ($state) {
        null => 'Not connected',
        'pending' => 'Awaiting setup',
        'connecting' => 'Connecting',
        'online' => 'Online',
        'offline' => 'Offline',
        'failed' => 'Failed',
        default => ucfirst($state),
    };
    $tone = match ($state) {
        'pending', 'connecting' => 'pending',
        null => 'unknown',
        default => $state,
    };
@endphp
<x-ui.status-badge :status="$tone">{{ $label }}</x-ui.status-badge>
