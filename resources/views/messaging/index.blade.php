@php
    $filtered = collect($filters)->filter(fn ($value) => filled($value))->isNotEmpty();
    $eventLabel = fn ($event) => config('messaging.templates.'.$event->value.'.label') ?? ucfirst(str_replace('_', ' ', $event->value));
@endphp

<x-app-layout>
    <x-slot name="header">
        @include('messaging.partials.header', ['title' => 'Messages', 'subtitle' => 'Review SMS messages sent to subscribers.'])
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('messaging.partials.flash')
            @include('messaging.partials.provider-status')

            @if ($errors->any())
                <x-ui.alert-banner tone="danger">{{ $errors->first() }}</x-ui.alert-banner>
            @endif

            <div class="grid gap-4 grid-cols-2 lg:grid-cols-4">
                @foreach ($statuses as $status)
                    <x-ui.stat-card :label="ucfirst($status->value)" :value="number_format((int) ($counts[$status->value] ?? 0))" :href="route('messages.index', ['status' => $status->value])" />
                @endforeach
            </div>

            <x-ui.card>
                <form method="GET" action="{{ route('messages.index') }}" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4 lg:items-end">
                    @if ($subscriber)
                        <input type="hidden" name="subscriber_id" value="{{ $subscriber->id }}">
                    @endif
                    <div class="sm:col-span-2">
                        <x-input-label for="q" value="Search" />
                        <x-text-input id="q" name="q" type="search" class="mt-1 block w-full text-sm" :value="$filters['q'] ?? ''" placeholder="Phone, subscriber name or account number" />
                    </div>
                    <div>
                        <x-input-label for="status" value="Status" />
                        <select id="status" name="status" class="mt-1 block w-full text-sm">
                            <option value="">All statuses</option>
                            @foreach ($statuses as $status)
                                <option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ ucfirst($status->value) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="event" value="Type" />
                        <select id="event" name="event" class="mt-1 block w-full text-sm">
                            <option value="">All types</option>
                            @foreach ($events as $event)
                                <option value="{{ $event->value }}" @selected(($filters['event'] ?? '') === $event->value)>{{ $eventLabel($event) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="flex flex-wrap items-center gap-4 sm:col-span-2 lg:col-span-4">
                        <x-primary-button>Apply filters</x-primary-button>
                        @if ($filtered)
                            <a href="{{ route('messages.index') }}" class="macho-inline-link text-sm">Clear</a>
                        @endif
                        @if ($subscriber)
                            <span class="text-sm text-slate-600">Showing messages for {{ $subscriber->name }}</span>
                        @endif
                    </div>
                </form>
            </x-ui.card>

            <x-ui.table-shell :title="$messages->total().' '.\Illuminate\Support\Str::plural('message', $messages->total())" :subtitle="'Times shown in '.$timezone">
                @if ($messages->isEmpty())
                    @if ($filtered)
                        <x-ui.empty-state label="Messages" title="No matching messages" message="Try a different search or clear the filters." action="Clear filters" :href="route('messages.index')" />
                    @else
                        <x-ui.empty-state label="Messages" title="No messages yet" message="Payment receipts, voucher notices and expiry messages will appear here." action="Review templates" :href="route('messages.templates.index')" />
                    @endif
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>Recipient</th>
                                    <th>Type</th>
                                    <th>Message</th>
                                    <th>Status</th>
                                    <th>Created</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($messages as $message)
                                    <tr>
                                        <td data-label="Recipient" class="whitespace-nowrap">
                                            <a href="{{ route('messages.show', $message) }}" class="macho-inline-link">{{ $message->subscriber?->name ?? $message->recipient }}</a>
                                            @if ($message->subscriber)
                                                <div class="text-xs text-slate-500">{{ $message->recipient }}</div>
                                            @endif
                                        </td>
                                        <td data-label="Type" class="whitespace-nowrap">{{ $message->eventLabel() }}</td>
                                        <td data-label="Message" class="max-w-md">
                                            @php $hidden = $message->hiddenReason(auth()->user()); @endphp
                                            @if ($hidden === 'credentials')
                                                <span class="text-slate-500">Hidden credentials</span>
                                            @elseif ($hidden === 'voucher')
                                                <span class="text-slate-500">Hidden voucher code</span>
                                            @else
                                                {{ \Illuminate\Support\Str::limit($message->body, 90) }}
                                            @endif
                                            @if ($message->error)
                                                <div class="text-xs text-red-700">{{ $message->error }}</div>
                                            @endif
                                        </td>
                                        <td data-label="Status">@include('messaging.partials.status')</td>
                                        <td data-label="Created" class="whitespace-nowrap">{{ $message->created_at?->setTimezone($timezone)->format('j M Y, H:i') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-ui.pagination :items="$messages" />
                @endif
            </x-ui.table-shell>
        </div>
    </div>
</x-app-layout>
