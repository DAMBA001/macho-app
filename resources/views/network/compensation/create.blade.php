@php
    $time = fn ($value) => $value ? $value->copy()->setTimezone($timezone)->format('j M Y, H:i') : 'None';
    $selected = array_map('intval', array_filter((array) old('subscriber_ids', []), 'is_scalar'));
@endphp

<x-app-layout>
    <x-slot name="header">
        @include('network.partials.header', [
            'eyebrow' => 'Outage compensation',
            'title' => $router->name,
            'subtitle' => 'Give selected subscribers of this router extra time after an outage.',
            'back' => route('routers.show', $router),
            'backLabel' => 'Back to router',
        ])
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
            @include('network.partials.flash')

            <x-ui.card title="Select subscribers" subtitle="You will review the list before anything changes.">
                <form method="GET" action="{{ route('routers.compensation.create', $router) }}" class="mb-5 flex flex-col gap-2 sm:flex-row">
                    <x-text-input name="q" type="search" class="block w-full" :value="$search" placeholder="Search name, username or account number" aria-label="Search subscribers" />
                    <button type="submit" class="macho-secondary-action">Search</button>
                    @if ($search !== '')
                        <a href="{{ route('routers.compensation.create', $router) }}" class="macho-secondary-action">Clear search</a>
                    @endif
                </form>

                @if ($subscribers->isEmpty())
                    <x-ui.empty-state label="Subscribers" title="No subscribers found" message="{{ $search !== '' ? 'No subscriber on this router matches the search.' : 'No subscribers are assigned to this router.' }}" />
                @else
                    @if ($total > $subscribers->count())
                        <x-ui.alert-banner tone="warning" class="mb-4">Showing the first {{ $subscribers->count() }} of {{ $total }} subscribers. Search to find others.</x-ui.alert-banner>
                    @endif

                    <form method="POST" action="{{ route('routers.compensation.preview', $router) }}" x-data="{ count: 0, boxes() { return [...$root.querySelectorAll('input[data-subscriber]')] }, recount() { this.count = this.boxes().filter(i => i.checked).length }, setAll(on) { this.boxes().forEach(i => i.checked = on); this.recount() } }" x-init="recount()" @change="recount()">
                        @csrf
                        <div class="mb-3 flex flex-wrap items-center gap-3 text-sm">
                            <button type="button" class="macho-secondary-action" @click="setAll(true)">Select all shown</button>
                            <button type="button" class="macho-secondary-action" @click="setAll(false)">Clear</button>
                            <span class="text-slate-600"><span x-text="count">{{ count($selected) }}</span> selected</span>
                        </div>
                        <x-input-error :messages="array_merge($errors->get('subscriber_ids'), collect($errors->get('subscriber_ids.*'))->flatten()->all())" class="mb-3" />

                        <div class="macho-table macho-table-stacked">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr>
                                        <th>Select</th>
                                        <th>Subscriber</th>
                                        <th>Package</th>
                                        <th>Expires</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($subscribers as $subscriber)
                                        @php $problem = $problems[$subscriber->id]; @endphp
                                        <tr>
                                            <td data-label="Select">
                                                @if ($problem)
                                                    <x-ui.status-badge status="warning">{{ $problem }}</x-ui.status-badge>
                                                @else
                                                    <input type="checkbox" data-subscriber name="subscriber_ids[]" value="{{ $subscriber->id }}" class="rounded border-slate-300" aria-label="Select {{ $subscriber->name }}" @checked(in_array($subscriber->id, $selected, true))>
                                                @endif
                                            </td>
                                            <td data-label="Subscriber">
                                                <span class="font-semibold text-slate-900">{{ $subscriber->name }}</span>
                                                <span class="block text-xs text-slate-500">{{ $subscriber->account_number }} · {{ $subscriber->username }}</span>
                                            </td>
                                            <td data-label="Package">{{ $subscriber->package?->name ?? '—' }}</td>
                                            <td data-label="Expires">{{ $time($subscriber->expires_at) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div class="mt-5 grid gap-4 sm:grid-cols-3">
                            <div>
                                <x-input-label for="minutes" value="Minutes to add" />
                                <x-text-input id="minutes" name="minutes" type="number" min="1" max="{{ $maxMinutes }}" class="mt-1 block w-full" :value="old('minutes', 60)" required />
                                <x-input-error :messages="$errors->get('minutes')" class="mt-2" />
                            </div>
                            <div class="sm:col-span-2">
                                <x-input-label for="note" value="Reason" />
                                <x-text-input id="note" name="note" type="text" maxlength="255" class="mt-1 block w-full" :value="old('note', \Illuminate\Support\Str::limit('Outage on '.$router->name, 250, ''))" required />
                                <x-input-error :messages="$errors->get('note')" class="mt-2" />
                            </div>
                        </div>
                        <x-primary-button class="mt-4">Preview compensation</x-primary-button>
                    </form>
                @endif
            </x-ui.card>

            @if ($runs->isNotEmpty())
                <x-ui.table-shell title="Earlier compensation runs">
                    <ul class="divide-y divide-slate-100 text-sm">
                        @foreach ($runs as $run)
                            <li class="flex flex-wrap items-center gap-3 py-3">
                                <a href="{{ route('routers.compensation.show', [$router, $run->id]) }}" class="macho-inline-link">{{ $run->payload['note'] ?? 'Compensation' }}</a>
                                <span>{{ count($run->result['compensated'] ?? []) }} compensated with {{ $run->payload['minutes'] ?? 0 }} minutes</span>
                                <span class="text-xs text-slate-500">{{ $time($run->created_at) }}</span>
                            </li>
                        @endforeach
                    </ul>
                </x-ui.table-shell>
            @endif
        </div>
    </div>
</x-app-layout>
