@php
    [$tone, $text] = match ($import->status) {
        'preview' => ['pending', 'Preview'],
        'queued' => ['pending', 'Queued'],
        'running' => ['pending', 'Importing'],
        'completed' => ['completed', 'Completed'],
        'failed' => ['failed', 'Stopped'],
        'discarded' => ['unknown', 'Discarded'],
        'expired' => ['unknown', 'Expired'],
        default => ['unknown', ucfirst($import->status)],
    };
@endphp
<x-ui.status-badge :status="$tone">{{ $text }}</x-ui.status-badge>
