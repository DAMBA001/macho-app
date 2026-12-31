@php
    $tone = match ($item->status) {
        \App\Enums\EquipmentStatus::InStock => 'success',
        \App\Enums\EquipmentStatus::Assigned => 'unknown',
        \App\Enums\EquipmentStatus::Returned => 'pending',
        \App\Enums\EquipmentStatus::Damaged => 'failed',
        \App\Enums\EquipmentStatus::Sold => 'unknown',
    };
@endphp
<x-ui.status-badge :status="$tone">{{ \App\Services\Operations\EquipmentInventory::statusLabel($item->status) }}</x-ui.status-badge>
