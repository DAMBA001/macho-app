@use('App\Services\Operations\EquipmentInventory')
@use('App\Services\Operations\OperationsWorkspace')
@php
    $item = $equipment;
    $reason = $equipment->recoveryReason();
    $canManage = auth()->user()->can('equipment.manage');
    $text = fn ($value, string $default = '') => is_scalar($value) ? (string) $value : $default;
    $warranty = $equipment->warranty_ends_on
        ? $equipment->warranty_ends_on->format('j M Y').($equipment->warranty_ends_on->toDateString() < $today ? ' (ended)' : '')
        : '—';
    $facts = [
        'Type' => OperationsWorkspace::label('equipment.types', $equipment->type),
        'Model' => $equipment->model ?? '—',
        'Serial number' => $equipment->serial_number ?? '—',
        'MAC address' => $equipment->mac_address ?? '—',
        'Supplier' => $equipment->supplier ?? '—',
        'Site' => $equipment->site?->name ?? '—',
        'Purchased' => $equipment->purchased_on?->format('j M Y') ?? '—',
        'Warranty ends' => $warranty,
        'Price' => $equipment->price()->format(),
        'Amount paid' => $equipment->paid()->format(),
        'Unpaid' => $equipment->balance()->format(),
    ];
    $number = $text(old('account_number'), (string) ($suggested?->account_number ?? ''));
    $names = $subscribers->mapWithKeys(fn ($s) => [mb_strtolower($s->account_number) => $s->name])->all();
    if ($suggested) {
        $names[mb_strtolower($suggested->account_number)] = $suggested->name;
    }
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Equipment</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $equipment->name }}</h2>
                <p class="mt-2 text-sm">{{ $facts['Type'] }}{{ $equipment->model ? ' · '.$equipment->model : '' }}</p>
            </div>
            <div class="macho-page-actions">
                @if ($accessPointsUrl && $equipment->type === 'access_point')
                    <a href="{{ $accessPointsUrl }}" class="macho-dark-action" data-access-points-link>Access points</a>
                @endif
                <a href="{{ route('equipment.index') }}" class="macho-dark-action">All equipment</a>
                @if ($canManage)
                    <a href="{{ route('equipment.edit', $equipment) }}" class="macho-primary-action">Edit equipment</a>
                @endif
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('operations.partials.flash')

            @if ($reason)
                <x-ui.alert-banner tone="warning">This equipment should be recovered because the subscriber is {{ strtolower($reason) }}.</x-ui.alert-banner>
            @endif

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <div class="min-w-0 space-y-6 lg:col-span-2">
                    <x-ui.card>
                        <div class="mb-5">@include('operations.equipment.status')</div>
                        <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            @foreach ($facts as $label => $value)
                                <div>
                                    <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ $label }}</dt>
                                    <dd class="mt-1 break-words text-sm text-slate-900">{{ $value }}</dd>
                                </div>
                            @endforeach
                        </dl>
                        @if ($equipment->notes)
                            <p class="mt-5 whitespace-pre-line break-words border-t border-slate-100 pt-4 text-sm text-slate-700">{{ $equipment->notes }}</p>
                        @endif
                    </x-ui.card>

                    <x-ui.card title="Assignment history" :subtitle="'Times shown in '.$timezone">
                        @forelse ($history as $entry)
                            <div class="border-b border-slate-100 py-3 text-sm last:border-0">
                                <p class="font-semibold text-slate-900">
                                    {{ $entry->action === 'equipment.assigned' ? 'Assigned to' : 'Returned by' }}
                                    {{ $entry->context['subscriber_name'] ?? 'a subscriber' }}
                                    @if (! empty($entry->context['account_number']))
                                        <span class="font-normal text-slate-500">({{ $entry->context['account_number'] }})</span>
                                    @endif
                                </p>
                                <p class="text-xs text-slate-500">
                                    {{ $entry->created_at?->setTimezone($timezone)->format('j M Y, H:i') }}{{ $entry->user ? ' · '.$entry->user->name : '' }}
                                    @if (($entry->new_values['status'] ?? null) === 'damaged') · damaged @endif
                                </p>
                                @if (! empty($entry->context['note']))
                                    <p class="mt-1 whitespace-pre-line break-words text-slate-700">{{ $entry->context['note'] }}</p>
                                @endif
                            </div>
                        @empty
                            <p class="text-sm text-slate-500">{{ $equipment->isAssigned() ? 'No earlier assignment history is recorded.' : 'This equipment has not been assigned yet.' }}</p>
                        @endforelse
                    </x-ui.card>
                </div>

                <div class="min-w-0 space-y-6">
                    @if ($equipment->isAssigned())
                        <x-ui.card title="Held by">
                            @include('operations.equipment.holder', ['holder' => $equipment->subscriber])

                            @if ($canManage)
                                <form method="POST" action="{{ route('equipment.return', $equipment) }}" class="mt-5 space-y-4 border-t border-slate-100 pt-5">
                                    @csrf
                                    <div>
                                        <x-input-label for="condition" value="Condition on return" />
                                        <select id="condition" name="condition" class="mt-1 block w-full" required>
                                            <option value="returned">Working order</option>
                                            <option value="damaged" @selected(old('condition') === 'damaged')>Damaged</option>
                                        </select>
                                        <x-input-error :messages="$errors->get('condition')" class="mt-2" />
                                    </div>
                                    <div>
                                        <x-input-label for="note" value="Note (optional)" />
                                        <textarea id="note" name="note" rows="2" maxlength="500" class="mt-1 block w-full">{{ $text(old('note')) }}</textarea>
                                        <x-input-error :messages="$errors->get('note')" class="mt-2" />
                                    </div>
                                    <x-primary-button>Record return</x-primary-button>
                                </form>
                            @endif
                        </x-ui.card>
                    @elseif ($canManage && $equipment->canBeAssigned())
                        <x-ui.card title="Assign to subscriber">
                            <form method="POST" action="{{ route('equipment.assign', $equipment) }}" class="space-y-4"
                                  x-data="{ number: @js($number), names: @js((object) $names) }">
                                @csrf
                                <div>
                                    <x-input-label for="account_number" value="Subscriber account number" />
                                    <x-text-input id="account_number" name="account_number" type="text" list="subscriber-numbers" class="mt-1 block w-full"
                                        maxlength="32" autocomplete="off" required :value="$number" x-model="number" />
                                    <datalist id="subscriber-numbers">
                                        @foreach ($subscribers as $option)
                                            <option value="{{ $option->account_number }}">{{ $option->name }}</option>
                                        @endforeach
                                    </datalist>
                                    <p class="macho-form-help" x-text="names[number.trim().toLowerCase()] || (number ? 'This account number will be checked when you assign.' : 'Start typing a name or account number.')">Start typing a name or account number.</p>
                                    <x-input-error :messages="$errors->get('account_number')" class="mt-2" />
                                </div>
                                <div>
                                    <x-input-label for="note" value="Note (optional)" />
                                    <textarea id="note" name="note" rows="2" maxlength="500" class="mt-1 block w-full">{{ $text(old('note')) }}</textarea>
                                    <x-input-error :messages="$errors->get('note')" class="mt-2" />
                                </div>
                                <x-primary-button>Assign equipment</x-primary-button>
                            </form>
                        </x-ui.card>
                    @else
                        <x-ui.card title="Assignment">
                            <p class="text-sm text-slate-500">
                                {{ $equipment->canBeAssigned() ? 'This equipment is available to assign.' : 'Only equipment that is in stock or returned can be assigned.' }}
                            </p>
                        </x-ui.card>
                    @endif
                </div>
            </div>

            @if ($canManage && ! $equipment->isAssigned())
                <x-ui.delete-panel :action="route('equipment.destroy', $equipment)" title="Delete equipment"
                    message="Remove this item from the inventory. You may be asked to confirm your password." label="Delete equipment" />
            @endif
        </div>
    </div>
</x-app-layout>
