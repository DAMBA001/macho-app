@use('App\Services\Operations\OperationsWorkspace')
@php
    $canManage = auth()->user()->can('equipment.manage');
    $since = fn ($subscriber) => match (true) {
        $subscriber->trashed() => $subscriber->deleted_at,
        $subscriber->status === \App\Enums\SubscriberStatus::Blocked => $subscriber->blocked_at,
        default => $subscriber->accessEndsAt(),
    };
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Equipment</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Equipment to recover</h2>
                <p class="mt-2 text-sm">Devices still held by expired, blocked or deleted subscribers.</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('equipment.index') }}" class="macho-dark-action">All equipment</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('operations.partials.flash')

            <x-ui.table-shell :title="number_format($items->total()).' '.\Illuminate\Support\Str::plural('item', $items->total()).' to recover'" :subtitle="'Dates shown in '.$timezone">
                @if ($items->isEmpty())
                    <x-ui.empty-state label="Recovery" title="Nothing to recover" message="No expired, blocked or deleted subscriber is holding equipment." action="All equipment" :href="route('equipment.index')" />
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>Subscriber</th>
                                    <th>Contact</th>
                                    <th>Reason</th>
                                    <th>Equipment</th>
                                    <th>Serial / MAC</th>
                                    @if ($canManage)
                                        <th class="text-right">Return</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($items as $item)
                                    @php $date = $since($item->subscriber); @endphp
                                    <tr>
                                        <td data-label="Subscriber">@include('operations.equipment.holder', ['holder' => $item->subscriber])</td>
                                        <td data-label="Contact">
                                            <div>{{ $item->subscriber->phone ?: '—' }}</div>
                                            @if ($item->subscriber->address)
                                                <div class="text-xs text-slate-500">{{ $item->subscriber->address }}</div>
                                            @endif
                                        </td>
                                        <td data-label="Reason">
                                            <x-ui.status-badge :status="$item->recoveryReason() === 'Expired' ? 'warning' : 'failed'">{{ $item->recoveryReason() }}</x-ui.status-badge>
                                            @if ($date)
                                                <div class="mt-1 text-xs text-slate-500">Since {{ $date->copy()->setTimezone($timezone)->format('j M Y') }}</div>
                                            @endif
                                        </td>
                                        <td data-label="Equipment">
                                            <a href="{{ route('equipment.show', $item) }}" class="macho-inline-link">{{ $item->name }}</a>
                                            <div class="text-xs text-slate-500">{{ OperationsWorkspace::label('equipment.types', $item->type) }}{{ $item->model ? ' · '.$item->model : '' }}</div>
                                        </td>
                                        <td data-label="Serial / MAC">
                                            <div>{{ $item->serial_number ?? '—' }}</div>
                                            @if ($item->mac_address)
                                                <div class="macho-id text-slate-500">{{ $item->mac_address }}</div>
                                            @endif
                                        </td>
                                        @if ($canManage)
                                            <td data-label="Return" class="text-right">
                                                <form method="POST" action="{{ route('equipment.return', $item) }}" class="macho-table-actions items-center"
                                                      @submit="if (! window.confirm('Record that this equipment has been returned?')) $event.preventDefault()" x-data>
                                                    @csrf
                                                    <input type="hidden" name="from" value="recovery">
                                                    <label class="sr-only" for="condition-{{ $item->id }}">Condition</label>
                                                    <select id="condition-{{ $item->id }}" name="condition" class="text-sm">
                                                        <option value="returned">Working</option>
                                                        <option value="damaged">Damaged</option>
                                                    </select>
                                                    <button type="submit" class="macho-secondary-action">Mark returned</button>
                                                </form>
                                            </td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-ui.pagination :items="$items" />
                @endif
            </x-ui.table-shell>
        </div>
    </div>
</x-app-layout>
