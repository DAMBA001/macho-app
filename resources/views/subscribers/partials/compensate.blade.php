@php
    $compensateErrors = $errors->getBag('compensate');
    $previous = fn (string $field, $default = '') => $compensateErrors->any() ? old($field, $default) : $default;
@endphp

<x-ui.card title="Compensate" subtitle="Add free time to this subscriber">
    @if ($subscriber->expires_at === null)
        <p class="text-sm text-slate-500">A subscriber without an expiry cannot be compensated.</p>
    @else
        <form method="POST" action="{{ route('subscribers.compensate', $subscriber) }}" class="space-y-4">
            @csrf
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <x-input-label for="amount" value="Time" />
                    <x-text-input id="amount" name="amount" type="number" min="1" step="1" class="mt-1 block w-full" :value="$previous('amount', 1)" required />
                </div>
                <div>
                    <x-input-label for="unit" value="Unit" />
                    <select id="unit" name="unit" class="mt-1 block w-full" required>
                        @foreach (['minutes' => 'Minutes', 'hours' => 'Hours', 'days' => 'Days'] as $unit => $label)
                            <option value="{{ $unit }}" @selected($previous('unit', 'hours') === $unit)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <x-input-error :messages="array_merge($compensateErrors->get('amount'), $compensateErrors->get('unit'))" />
            <div>
                <x-input-label for="compensation_note" value="Reason" />
                <textarea id="compensation_note" name="compensation_note" rows="2" maxlength="255" required class="mt-1 block w-full">{{ $previous('compensation_note') }}</textarea>
                <x-input-error :messages="$compensateErrors->get('compensation_note')" class="mt-2" />
            </div>
            <x-primary-button>Add compensation</x-primary-button>
        </form>
    @endif
</x-ui.card>
