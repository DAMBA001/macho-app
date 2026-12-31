@php
    $state = $subscriber->status->value;
    if ($state === 'active' && $subscriber->isExpired()) {
        $state = 'expired';
    } elseif ($state === 'active' && $subscriber->isInGrace()) {
        $state = 'grace';
    }
    $tone = ['active' => 'active', 'grace' => 'warning', 'expired' => 'warning', 'paused' => 'unknown', 'blocked' => 'failed'][$state];
@endphp
<x-ui.status-badge :status="$tone">{{ $state === 'grace' ? 'In grace' : ucfirst($state) }}</x-ui.status-badge>
