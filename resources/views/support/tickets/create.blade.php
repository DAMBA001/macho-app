@php
    $select = 'mt-1 block w-full';
    $value = fn (string $field, string $default = '') => is_scalar(old($field, $default)) ? (string) old($field, $default) : $default;
    $max = (int) config('support.max_text');
@endphp

<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title">Support</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">New ticket</h2>
            <p class="mt-2 text-sm">Record a customer issue and who will handle it.</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('support.partials.flash')

            <form method="POST" action="{{ route('tickets.store') }}" class="space-y-6">
                @csrf
                <x-ui.card title="Issue">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <x-input-label for="subscriber_id" value="Subscriber" />
                            <select id="subscriber_id" name="subscriber_id" class="{{ $select }}">
                                <option value="">No subscriber</option>
                                @foreach ($subscribers as $option)
                                    <option value="{{ $option->id }}" @selected($value('subscriber_id', (string) $selected?->id) === (string) $option->id)>{{ $option->name }} · {{ $option->account_number }}{{ $option->phone ? ' · '.$option->phone : '' }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('subscriber_id')" class="mt-2" />
                        </div>
                        <div class="sm:col-span-2">
                            <x-input-label for="subject" value="Subject" />
                            <x-text-input id="subject" name="subject" type="text" class="mt-1 block w-full" :value="$value('subject')" required maxlength="255" />
                            <x-input-error :messages="$errors->get('subject')" class="mt-2" />
                        </div>
                        <div class="sm:col-span-2">
                            <x-input-label for="description" value="Description" />
                            <textarea id="description" name="description" rows="5" maxlength="{{ $max }}" class="mt-1 block w-full">{{ $value('description') }}</textarea>
                            <x-input-error :messages="$errors->get('description')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="category" value="Category" />
                            <select id="category" name="category" class="{{ $select }}">
                                <option value="">Uncategorized</option>
                                @foreach ($categories as $key => $name)
                                    <option value="{{ $key }}" @selected($value('category') === (string) $key)>{{ $name }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('category')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="priority" value="Priority" />
                            <select id="priority" name="priority" class="{{ $select }}">
                                @foreach ($priorities as $priority)
                                    <option value="{{ $priority->value }}" @selected($value('priority', 'normal') === $priority->value)>{{ ucfirst($priority->value) }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('priority')" class="mt-2" />
                        </div>
                    </div>
                </x-ui.card>

                <x-ui.card title="Handling">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <x-input-label for="assigned_to" value="Assignee" />
                            <select id="assigned_to" name="assigned_to" class="{{ $select }}">
                                <option value="">Unassigned</option>
                                @foreach ($staff as $member)
                                    <option value="{{ $member->id }}" @selected($value('assigned_to') === (string) $member->id)>{{ $member->name }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('assigned_to')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="due_at" value="Due date" />
                            <x-text-input id="due_at" name="due_at" type="datetime-local" class="mt-1 block w-full" :value="$value('due_at')" />
                            <p class="macho-form-help">In {{ $timezone }}. {{ $defaultDueDates ? 'Leave empty to use the default for this priority.' : 'Leave empty for no due date.' }}</p>
                            <x-input-error :messages="$errors->get('due_at')" class="mt-2" />
                        </div>
                    </div>
                </x-ui.card>

                <div class="flex flex-wrap items-center gap-3">
                    <x-primary-button>Open ticket</x-primary-button>
                    <a href="{{ route('tickets.index') }}" class="macho-secondary-action">Cancel</a>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
