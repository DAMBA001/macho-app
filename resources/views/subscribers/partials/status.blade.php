@php
    $state = $subscriber->status->value;
    if ($state === 'active' && $subscriber->isExpired()) {
        $state = 'expired';
    }
    $tone = ['active' => 'active', 'expired' => 'warning', 'paused' => 'unknown', 'blocked' => 'failed'][$state];
@endphp
<x-ui.status-badge :status="$tone">{{ ucfirst($state) }}</x-ui.status-badge>
