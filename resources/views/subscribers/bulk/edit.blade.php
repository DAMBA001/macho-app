@php
    $previous = $draft['preview'] ?? [];
    $value = fn (string $field, string $key, $default) => $errors->any() && is_scalar(old($field)) ? old($field) : ($previous[$key] ?? $default);
    $eligible = $rows->whereNull('problem')->count();
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Subscribers</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Compensate subscribers</h2>
                <p class="mt-2 text-sm">Choose how much free time to add. You will review the result before anything changes.</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('subscribers.index') }}" class="macho-dark-action">Back to subscribers</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if ($errors->has('subscriber_ids'))
                <x-ui.alert-banner tone="danger">{{ $errors->first('subscriber_ids') }}</x-ui.alert-banner>
            @endif

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <div class="min-w-0">
                    <x-ui.card title="Compensation">
                        @if ($eligible === 0)
                            <p class="text-sm text-slate-500">None of the selected subscribers can be compensated. Subscribers without an expiry are skipped.</p>
                        @else
                            <form method="POST" action="{{ route('subscribers.bulk.compensation.preview', $draft['run']) }}" class="space-y-4">
                                @csrf
                                <div class="grid grid-cols-2 gap-3">
                                    <div>
                                        <x-input-label for="amount" value="Time" />
                                        <x-text-input id="amount" name="amount" type="number" min="1" step="1" class="mt-1 block w-full" :value="$value('amount', 'amount', 1)" required />
                                    </div>
                                    <div>
                                        <x-input-label for="unit" value="Unit" />
                                        <select id="unit" name="unit" class="mt-1 block w-full" required>
                                            @foreach (['minutes' => 'Minutes', 'hours' => 'Hours', 'days' => 'Days'] as $unit => $label)
                                                <option value="{{ $unit }}" @selected($value('unit', 'unit', 'hours') === $unit)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                                <x-input-error :messages="array_merge($errors->get('amount'), $errors->get('unit'))" />
                                <div>
                                    <x-input-label for="compensation_note" value="Reason" />
                                    <textarea id="compensation_note" name="compensation_note" rows="3" maxlength="255" required class="mt-1 block w-full">{{ $value('compensation_note', 'note', '') }}</textarea>
                                    <x-input-error :messages="$errors->get('compensation_note')" class="mt-2" />
                                </div>
                                <x-primary-button>Preview compensation</x-primary-button>
                            </form>
                        @endif
                    </x-ui.card>
                </div>

                <div class="min-w-0 lg:col-span-2">
                    <x-ui.table-shell :title="$rows->count().' selected '.\Illuminate\Support\Str::plural('subscriber', $rows->count())" :subtitle="'Times shown in '.$timezone">
                        @if ($rows->isEmpty())
                            <x-ui.empty-state label="Subscribers" title="No subscribers left" message="The selected subscribers are no longer available." action="Back to subscribers" :href="route('subscribers.index')" />
                        @else
                            <div class="macho-table macho-table-stacked">
                                <table class="w-full">
                                    <thead><tr><th>Subscriber</th><th>Package</th><th>Status</th><th>Expires</th></tr></thead>
                                    <tbody>
                                        @foreach ($rows as $row)
                                            @php $subscriber = $row['subscriber']; @endphp
                                            <tr>
                                                <td data-label="Subscriber">
                                                    <span class="font-bold text-slate-900">{{ $subscriber->name }}</span>
                                                    <div class="font-mono text-xs text-slate-500">{{ $subscriber->account_number }}</div>
                                                </td>
                                                <td data-label="Package">{{ $subscriber->package?->name ?? '—' }}</td>
                                                <td data-label="Status">@include('subscribers.partials.status')</td>
                                                <td data-label="Expires">
                                                    @if ($row['problem'] !== null)
                                                        <x-ui.status-badge status="warning">Skipped: {{ $row['problem'] }}</x-ui.status-badge>
                                                    @else
                                                        {{ $subscriber->expires_at->setTimezone($timezone)->format('j M Y, H:i') }}
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </x-ui.table-shell>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
