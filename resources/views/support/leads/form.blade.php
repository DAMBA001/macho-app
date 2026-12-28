@php
    $editing = $lead !== null;
    $select = 'mt-1 block w-full';
    $value = function (string $field, string $default = '') use ($lead) {
        $current = $lead?->getAttribute($field) ?? $default;
        $current = $current instanceof \BackedEnum ? $current->value : $current;
        $old = old($field, $current);

        return is_scalar($old) ? (string) $old : '';
    };
    $nextAt = old('next_action_at', $lead?->next_action_at?->setTimezone($timezone)->format('Y-m-d\TH:i'));
    $nextAt = is_scalar($nextAt) ? (string) $nextAt : '';
    $max = (int) config('support.max_text');
@endphp

<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title">Sales</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $editing ? 'Edit lead' : 'New lead' }}</h2>
            <p class="mt-2 text-sm">{{ $editing ? $lead->name : 'Record a prospective customer and the next step.' }}</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('support.partials.flash')

            <form method="POST" action="{{ $editing ? route('leads.update', $lead) : route('leads.store') }}" class="space-y-6">
                @csrf
                @if ($editing)
                    @method('PUT')
                @endif

                <x-ui.card title="Contact">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <x-input-label for="name" value="Name" />
                            <x-text-input id="name" name="name" type="text" class="mt-1 block w-full" :value="$value('name')" required maxlength="255" />
                            <x-input-error :messages="$errors->get('name')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="phone" value="Phone" />
                            <x-text-input id="phone" name="phone" type="tel" class="mt-1 block w-full" :value="$value('phone')" required maxlength="32" />
                            <x-input-error :messages="$errors->get('phone')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="email" value="Email" />
                            <x-text-input id="email" name="email" type="email" class="mt-1 block w-full" :value="$value('email')" maxlength="255" />
                            <x-input-error :messages="$errors->get('email')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="address" value="Address" />
                            <x-text-input id="address" name="address" type="text" class="mt-1 block w-full" :value="$value('address')" maxlength="255" />
                            <x-input-error :messages="$errors->get('address')" class="mt-2" />
                        </div>
                    </div>
                </x-ui.card>

                <x-ui.card title="Pipeline">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <x-input-label for="stage" value="Stage" />
                            <select id="stage" name="stage" class="{{ $select }}" required>
                                @foreach ($stages as $stage)
                                    <option value="{{ $stage->value }}" @selected($value('stage', 'new') === $stage->value)>{{ ucfirst($stage->value) }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('stage')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="assigned_to" value="Owner" />
                            <select id="assigned_to" name="assigned_to" class="{{ $select }}">
                                <option value="">Unassigned</option>
                                @foreach ($staff as $member)
                                    <option value="{{ $member->id }}" @selected($value('assigned_to', $editing ? '' : (string) auth()->id()) === (string) $member->id)>{{ $member->name }}{{ $member->isActiveStaff() ? '' : ' (inactive)' }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('assigned_to')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="source" value="Source" />
                            <x-text-input id="source" name="source" type="text" list="lead-sources" class="mt-1 block w-full" :value="$value('source')" maxlength="48" />
                            <datalist id="lead-sources">
                                @foreach ($sources as $source)
                                    <option value="{{ $source }}"></option>
                                @endforeach
                            </datalist>
                            <x-input-error :messages="$errors->get('source')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="package_id" value="Interested package" />
                            <select id="package_id" name="package_id" class="{{ $select }}">
                                <option value="">Not sure yet</option>
                                @foreach ($packages as $package)
                                    <option value="{{ $package->id }}" @selected($value('package_id') === (string) $package->id)>{{ $package->name }}{{ $package->trashed() ? ' (archived)' : '' }} · {{ $package->price()->format() }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('package_id')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="next_action" value="Next action" />
                            <x-text-input id="next_action" name="next_action" type="text" class="mt-1 block w-full" :value="$value('next_action')" maxlength="255" placeholder="Call back, visit site" />
                            <x-input-error :messages="$errors->get('next_action')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="next_action_at" value="Next action date" />
                            <x-text-input id="next_action_at" name="next_action_at" type="datetime-local" class="mt-1 block w-full" :value="$nextAt" />
                            <p class="macho-form-help">In {{ $timezone }}.</p>
                            <x-input-error :messages="$errors->get('next_action_at')" class="mt-2" />
                        </div>
                        <div class="sm:col-span-2">
                            <x-input-label for="notes" value="Notes" />
                            <textarea id="notes" name="notes" rows="4" maxlength="{{ $max }}" class="mt-1 block w-full">{{ $value('notes') }}</textarea>
                            <x-input-error :messages="$errors->get('notes')" class="mt-2" />
                        </div>
                    </div>
                </x-ui.card>

                <div class="flex flex-wrap items-center gap-3">
                    <x-primary-button>{{ $editing ? 'Save lead' : 'Add lead' }}</x-primary-button>
                    <a href="{{ $editing ? route('leads.show', $lead) : route('leads.index') }}" class="macho-secondary-action">Cancel</a>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
