@use('App\Enums\DurationUnit')
@use('App\Enums\PackageStatus')
@use('App\Services\Packages\PackageUnits')
@php
    $field = fn (string $name) => is_scalar($value = old($name, $values[$name])) ? $value : null;
    $select = 'mt-1 block w-full rounded-md border-slate-300 shadow-sm focus:border-cyan-500 focus:ring-cyan-500';
    $hasOld = session()->hasOldInput();
    $burstOn = $hasOld ? in_array(old('burst_enabled'), ['1', 1, true, 'on'], true) : $values['burst_enabled'];
    $selectedRouters = array_map('intval', array_filter((array) ($hasOld ? old('router_ids', []) : $values['router_ids']), 'is_scalar'));
    $exponent = \App\Support\Money::exponentFor($currency);
    $fupOn = $hasOld ? in_array(old('fup_enabled'), ['1', 1, true, 'on'], true) : $values['fup_enabled'];
    $fupAction = $field('fup_action') ?: \App\Models\Package::FUP_THROTTLE;
    $isPppoe = $field('type') === 'pppoe';
@endphp

@if ($errors->any())
    <x-ui.alert-banner tone="danger" role="alert">Check the highlighted fields and try again.</x-ui.alert-banner>
@endif

<x-ui.card title="Details">
    <div class="grid gap-5 sm:grid-cols-2">
        <div class="sm:col-span-2">
            <x-input-label for="name" value="Name" />
            <x-text-input id="name" name="name" type="text" maxlength="120" class="mt-1 block w-full" :value="$field('name')" required />
            <x-input-error :messages="$errors->get('name')" class="mt-2" />
        </div>
        <div>
            <x-input-label for="type" value="Type" />
            <select id="type" name="type" class="{{ $select }}" required>
                @foreach (PackageUnits::types() as $type)
                    <option value="{{ $type->value }}" @selected($field('type') === $type->value)>{{ PackageUnits::typeLabel($type) }}</option>
                @endforeach
            </select>
            <x-input-error :messages="$errors->get('type')" class="mt-2" />
        </div>
        <div>
            <x-input-label for="status" value="Status" />
            <select id="status" name="status" class="{{ $select }}" required>
                @foreach (PackageStatus::cases() as $status)
                    <option value="{{ $status->value }}" @selected($field('status') === $status->value)>{{ PackageUnits::statusLabel($status) }}</option>
                @endforeach
            </select>
            <p class="macho-form-help">{{ implode(' ', array_map(PackageUnits::statusHelp(...), PackageStatus::cases())) }}</p>
            <x-input-error :messages="$errors->get('status')" class="mt-2" />
        </div>
        <div class="sm:col-span-2">
            <x-input-label for="description" value="Description (optional)" />
            <textarea id="description" name="description" rows="2" maxlength="1000" class="{{ $select }}">{{ $field('description') }}</textarea>
            <x-input-error :messages="$errors->get('description')" class="mt-2" />
        </div>
    </div>
</x-ui.card>

<x-ui.card title="Price and duration">
    <div class="grid gap-5 sm:grid-cols-3">
        <div>
            <x-input-label for="price" :value="'Price ('.$currency.')'" />
            <x-text-input id="price" name="price" type="text" :inputmode="$exponent > 0 ? 'decimal' : 'numeric'" class="mt-1 block w-full" :value="$field('price')" required />
            <p class="macho-form-help">{{ $exponent > 0 ? "Up to {$exponent} decimal places." : 'Whole amounts only.' }}</p>
            <x-input-error :messages="$errors->get('price')" class="mt-2" />
        </div>
        <div>
            <x-input-label for="duration_value" value="Duration" />
            <x-text-input id="duration_value" name="duration_value" type="number" min="1" step="1" class="mt-1 block w-full" :value="$field('duration_value')" required />
            <x-input-error :messages="$errors->get('duration_value')" class="mt-2" />
        </div>
        <div>
            <x-input-label for="duration_unit" value="Duration unit" />
            <select id="duration_unit" name="duration_unit" class="{{ $select }}" required>
                @foreach (['Fixed' => false, 'Calendar' => true] as $group => $calendar)
                    <optgroup label="{{ $group }}">
                        @foreach (DurationUnit::cases() as $unit)
                            @continue(PackageUnits::isCalendar($unit) !== $calendar)
                            <option value="{{ $unit->value }}" @selected($field('duration_unit') === $unit->value)>{{ PackageUnits::durationUnitLabel($unit) }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
            <x-input-error :messages="$errors->get('duration_unit')" class="mt-2" />
        </div>
    </div>
    <p class="macho-form-help mt-3">Fixed durations add the same length every time. Calendar months and years end on the same date, or on the last day of a shorter month.</p>

    <div class="mt-6 border-t border-slate-100 pt-5"
         x-data="{ pppoe: @js($isPppoe) }"
         x-init="$el.closest('form').querySelector('#type').addEventListener('change', (event) => pppoe = event.target.value === 'pppoe')"
         x-show="pppoe" @unless ($isPppoe) style="display: none;" @endunless>
        <div class="grid gap-5 sm:grid-cols-3">
            <div>
                <x-input-label for="grace" value="Grace period (optional)" />
                <x-text-input id="grace" name="grace" type="number" min="0" step="1" class="mt-1 block w-full" :value="$field('grace')" placeholder="None" />
                <x-input-error :messages="$errors->get('grace')" class="mt-2" />
            </div>
            <div>
                <x-input-label for="grace_unit" value="Grace unit" />
                <select id="grace_unit" name="grace_unit" class="{{ $select }}">
                    @foreach (PackageUnits::GRACE as $unit => $info)
                        <option value="{{ $unit }}" @selected(($field('grace_unit') ?: 'days') === $unit)>{{ $info['label'] }}</option>
                    @endforeach
                </select>
                <x-input-error :messages="$errors->get('grace_unit')" class="mt-2" />
            </div>
        </div>
        <p class="macho-form-help mt-3">PPPoE subscribers stay online for this long after their expiry. Changes also apply to subscribers who still have time left.</p>
    </div>
</x-ui.card>

<x-ui.card title="Speed">
    <div class="grid gap-5 sm:grid-cols-3">
        <div>
            <x-input-label for="speed_unit" value="Speed unit" />
            <select id="speed_unit" name="speed_unit" class="{{ $select }}">
                @foreach (PackageUnits::SPEEDS as $unit => $info)
                    <option value="{{ $unit }}" @selected($field('speed_unit') === $unit)>{{ $info['label'] }}</option>
                @endforeach
            </select>
            <p class="macho-form-help">Applies to every speed on this form.</p>
            <x-input-error :messages="$errors->get('speed_unit')" class="mt-2" />
        </div>
        @foreach (['download' => 'Download speed', 'upload' => 'Upload speed'] as $name => $label)
            <div>
                <x-input-label :for="$name" :value="$label" />
                <x-text-input :id="$name" :name="$name" type="text" inputmode="decimal" class="mt-1 block w-full" :value="$field($name)" required />
                <x-input-error :messages="$errors->get($name)" class="mt-2" />
            </div>
        @endforeach
    </div>

    <div class="mt-6 border-t border-slate-100 pt-5" x-data="{ burst: @js($burstOn) }">
        <input type="hidden" name="burst_enabled" value="0">
        <label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700">
            <input type="checkbox" name="burst_enabled" value="1" x-model="burst" @checked($burstOn) class="rounded border-slate-300 text-cyan-600 focus:ring-cyan-500">
            Allow burst speeds
        </label>
        <p class="macho-form-help">Customers can briefly go faster while their average use stays below the threshold.</p>

        <div x-show="burst" @unless ($burstOn) style="display: none;" @endunless class="mt-4 grid gap-5 sm:grid-cols-2">
            @foreach ([
                'burst_download' => 'Burst download speed',
                'burst_upload' => 'Burst upload speed',
                'burst_threshold_download' => 'Download burst threshold',
                'burst_threshold_upload' => 'Upload burst threshold',
            ] as $name => $label)
                <div>
                    <x-input-label :for="$name" :value="$label" />
                    <x-text-input :id="$name" :name="$name" type="text" inputmode="decimal" class="mt-1 block w-full" :value="$field($name)" />
                    <x-input-error :messages="$errors->get($name)" class="mt-2" />
                </div>
            @endforeach
            <div>
                <x-input-label for="burst_seconds" value="Burst time (seconds)" />
                <x-text-input id="burst_seconds" name="burst_seconds" type="number" min="1" max="86400" step="1" class="mt-1 block w-full" :value="$field('burst_seconds')" />
                <x-input-error :messages="$errors->get('burst_seconds')" class="mt-2" />
            </div>
        </div>
    </div>
</x-ui.card>

<x-ui.card title="Limits">
    <div class="grid gap-5 sm:grid-cols-3">
        <div>
            <x-input-label for="data_cap" value="Data cap" />
            <x-text-input id="data_cap" name="data_cap" type="text" inputmode="decimal" class="mt-1 block w-full" :value="$field('data_cap')" placeholder="Unlimited" />
            <p class="macho-form-help">Leave empty for unlimited. Required for data bundles.</p>
            <x-input-error :messages="$errors->get('data_cap')" class="mt-2" />
        </div>
        <div>
            <x-input-label for="data_cap_unit" value="Data unit" />
            <select id="data_cap_unit" name="data_cap_unit" class="{{ $select }}">
                @foreach (PackageUnits::DATA as $unit => $info)
                    @continue(in_array($unit, ['kb', 'bytes'], true) && $field('data_cap_unit') !== $unit)
                    <option value="{{ $unit }}" @selected($field('data_cap_unit') === $unit)>{{ $info['label'] }}</option>
                @endforeach
            </select>
            <p class="macho-form-help">1 GB is 1,000 MB.</p>
            <x-input-error :messages="$errors->get('data_cap_unit')" class="mt-2" />
        </div>
        <div>
            <x-input-label for="device_limit" value="Device limit" />
            <x-text-input id="device_limit" name="device_limit" type="number" min="1" max="1000" step="1" class="mt-1 block w-full" :value="$field('device_limit')" required />
            <p class="macho-form-help">Devices that can be online at the same time.</p>
            <x-input-error :messages="$errors->get('device_limit')" class="mt-2" />
        </div>
    </div>

    <div class="mt-6 border-t border-slate-100 pt-5" x-data="{ fup: @js($fupOn), action: @js($fupAction) }">
        <input type="hidden" name="fup_enabled" value="0">
        <label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700">
            <input type="checkbox" name="fup_enabled" value="1" x-model="fup" @checked($fupOn) class="rounded border-slate-300 text-cyan-600 focus:ring-cyan-500">
            Apply a fair-use policy
        </label>
        <p class="macho-form-help">Once a subscriber uses this much data in a billing cycle, slow them down or block access until the next renewal.</p>

        <div x-show="fup" @unless ($fupOn) style="display: none;" @endunless class="mt-4 space-y-5">
            <div class="grid gap-5 sm:grid-cols-3">
                <div>
                    <x-input-label for="fup_limit" value="Fair-use limit" />
                    <x-text-input id="fup_limit" name="fup_limit" type="text" inputmode="decimal" class="mt-1 block w-full" :value="$field('fup_limit')" />
                    <x-input-error :messages="$errors->get('fup_limit')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="fup_limit_unit" value="Fair-use unit" />
                    <select id="fup_limit_unit" name="fup_limit_unit" class="{{ $select }}">
                        @foreach (PackageUnits::DATA as $unit => $info)
                            @continue(in_array($unit, ['kb', 'bytes'], true) && $field('fup_limit_unit') !== $unit)
                            <option value="{{ $unit }}" @selected(($field('fup_limit_unit') ?: 'gb') === $unit)>{{ $info['label'] }}</option>
                        @endforeach
                    </select>
                    <x-input-error :messages="$errors->get('fup_limit_unit')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="fup_action" value="When reached" />
                    <select id="fup_action" name="fup_action" x-model="action" class="{{ $select }}">
                        @foreach (PackageUnits::FAIR_USE_ACTIONS as $value => $label)
                            <option value="{{ $value }}" @selected($fupAction === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <x-input-error :messages="$errors->get('fup_action')" class="mt-2" />
                </div>
            </div>
            <div x-show="action === 'throttle'" @unless ($fupAction === 'throttle') style="display: none;" @endunless class="grid gap-5 sm:grid-cols-2">
                @foreach (['fup_download' => 'Fair-use download speed', 'fup_upload' => 'Fair-use upload speed'] as $name => $label)
                    <div>
                        <x-input-label :for="$name" :value="$label" />
                        <x-text-input :id="$name" :name="$name" type="text" inputmode="decimal" class="mt-1 block w-full" :value="$field($name)" />
                        <p class="macho-form-help">In the speed unit chosen above.</p>
                        <x-input-error :messages="$errors->get($name)" class="mt-2" />
                    </div>
                @endforeach
            </div>
        </div>
    </div>
</x-ui.card>

<x-ui.card title="Routers" subtitle="Select routers to limit where this package is offered. With none selected, it is available on every router.">
    @if ($routers->isEmpty())
        <p class="text-sm text-slate-600">No routers have been added yet, so this package will be available on every router.</p>
    @else
        <fieldset>
            <legend class="sr-only">Routers</legend>
            <div class="grid gap-3 sm:grid-cols-2">
                @foreach ($routers as $router)
                    <label class="flex items-start gap-3 rounded-lg border border-slate-200 p-3 text-sm hover:bg-slate-50">
                        <input type="checkbox" name="router_ids[]" value="{{ $router->id }}" @checked(in_array((int) $router->id, $selectedRouters, true)) class="mt-0.5 rounded border-slate-300 text-cyan-600 focus:ring-cyan-500">
                        <span>
                            <span class="block font-semibold text-slate-900">{{ $router->name }}</span>
                            @if ($router->site)
                                <span class="block text-xs text-slate-500">{{ $router->site->name }}</span>
                            @endif
                        </span>
                    </label>
                @endforeach
            </div>
        </fieldset>
    @endif
    <x-input-error :messages="array_values(array_unique([...$errors->get('router_ids'), ...\Illuminate\Support\Arr::flatten($errors->get('router_ids.*'))]))" class="mt-2" />
</x-ui.card>
