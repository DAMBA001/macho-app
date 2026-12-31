@php
    $tone = match ($status) {
        \App\Enums\PackageStatus::Live => 'active',
        \App\Enums\PackageStatus::Hidden => 'pending',
        \App\Enums\PackageStatus::Off => 'offline',
    };
@endphp
<x-ui.status-badge :status="$tone">{{ \App\Services\Packages\PackageUnits::statusLabel($status) }}</x-ui.status-badge>
