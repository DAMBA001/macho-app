@php
    $tone = match ($lead->stage) {
        \App\Enums\LeadStage::New => 'pending',
        \App\Enums\LeadStage::Converted => 'success',
        \App\Enums\LeadStage::Lost => 'failed',
        default => 'unknown',
    };
@endphp
<x-ui.status-badge :status="$tone">{{ ucfirst($lead->stage->value) }}</x-ui.status-badge>
