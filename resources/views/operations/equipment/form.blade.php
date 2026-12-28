@use('App\Services\Operations\EquipmentInventory')
@php
    $editing = $equipment->exists;
    $back = $editing ? route('equipment.show', $equipment) : route('equipment.index');
    $exponent = \App\Support\Money::exponentFor($currency);
    $mode = $exponent > 0 ? 'decimal' : 'numeric';
    $siteOptions = ['' => 'No site'] + $sites->pluck('name', 'id')->all();
    $statusOptions = collect($statuses)->mapWithKeys(fn ($s) => [$s->value => EquipmentInventory::statusLabel($s)])->all();
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Equipment</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $editing ? 'Edit equipment' : 'Add equipment' }}</h2>
                <p class="mt-2 text-sm">{{ $editing ? $equipment->name : 'Add a device to the inventory.' }}</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ $back }}" class="macho-dark-action">{{ $editing ? 'Back to equipment' : 'All equipment' }}</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <form method="POST" action="{{ $editing ? route('equipment.update', $equipment) : route('equipment.store') }}" class="mx-auto max-w-3xl space-y-6 px-4 sm:px-6 lg:px-8">
            @csrf
            @if ($editing)
                @method('PUT')
            @endif
            @if ($subscriber)
                <input type="hidden" name="subscriber_id" value="{{ $subscriber->id }}">
                <x-ui.alert-banner>After saving, you can assign this equipment to {{ $subscriber->name }}.</x-ui.alert-banner>
            @endif

            @if ($errors->any())
                <x-ui.alert-banner tone="danger" role="alert">Check the highlighted fields and try again.</x-ui.alert-banner>
            @endif

            <x-ui.card title="Device">
                <div class="grid gap-5 sm:grid-cols-2">
                    @include('operations.partials.field', ['name' => 'name', 'label' => 'Name', 'required' => true, 'max' => 255, 'class' => 'sm:col-span-2', 'placeholder' => 'Customer router'])
                    @include('operations.partials.field', ['name' => 'type', 'label' => 'Type', 'type' => 'select', 'options' => $types, 'required' => true])
                    @if ($equipment->isAssigned())
                        <div>
                            <p class="block text-sm font-medium text-gray-700">Status</p>
                            <p class="mt-2 text-sm text-slate-700">Assigned. Record a return to change the status.</p>
                        </div>
                    @else
                        @include('operations.partials.field', ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => $statusOptions, 'required' => true])
                    @endif
                    @include('operations.partials.field', ['name' => 'model', 'label' => 'Model', 'max' => 255])
                    @include('operations.partials.field', ['name' => 'serial_number', 'label' => 'Serial number', 'max' => 255])
                    @include('operations.partials.field', ['name' => 'mac_address', 'label' => 'MAC address', 'max' => 32, 'placeholder' => 'AA:BB:CC:DD:EE:FF'])
                    @include('operations.partials.field', ['name' => 'site_id', 'label' => 'Site (optional)', 'type' => 'select', 'options' => $siteOptions])
                </div>
            </x-ui.card>

            <x-ui.card title="Purchase">
                <div class="grid gap-5 sm:grid-cols-2">
                    @include('operations.partials.field', ['name' => 'supplier', 'label' => 'Supplier', 'max' => 255, 'class' => 'sm:col-span-2'])
                    @include('operations.partials.field', ['name' => 'purchased_on', 'label' => 'Purchase date', 'type' => 'date'])
                    @include('operations.partials.field', ['name' => 'warranty_ends_on', 'label' => 'Warranty ends', 'type' => 'date'])
                    @include('operations.partials.field', ['name' => 'price', 'label' => 'Price ('.$currency.')', 'max' => 24, 'inputmode' => $mode, 'placeholder' => '0'])
                    @include('operations.partials.field', ['name' => 'paid', 'label' => 'Amount paid ('.$currency.')', 'max' => 24, 'inputmode' => $mode, 'placeholder' => '0'])
                    @include('operations.partials.field', ['name' => 'notes', 'label' => 'Notes (optional)', 'type' => 'textarea', 'max' => 2000, 'class' => 'sm:col-span-2'])
                </div>
            </x-ui.card>

            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                <a href="{{ $back }}" class="macho-inline-link text-sm">Cancel</a>
                <x-primary-button>{{ $editing ? 'Save changes' : 'Add equipment' }}</x-primary-button>
            </div>
        </form>
    </div>
</x-app-layout>
