@php
    $select = 'mt-1 block w-full text-sm';
    $filtered = collect($filters)->filter(fn ($value) => filled($value))->isNotEmpty();
    $when = fn ($date) => $date?->setTimezone($timezone)->format('j M Y, H:i');
    $label = fn ($enum) => ucfirst(str_replace('_', ' ', $enum->value));
    $scope = $subscriber ? ['subscriber_id' => $subscriber->id] : [];
    $createUrl = route('tickets.create', $subscriber && ! $subscriber->trashed() ? $scope : []);
    $count = fn (int $n) => number_format($n).' '.\Illuminate\Support\Str::plural('ticket', $n);
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title">Support</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Tickets</h2>
                <p class="mt-2 text-sm">Follow up on customer support requests.</p>
            </div>
            <div class="macho-page-actions">
                @can('tickets.manage')
                    <a href="{{ $createUrl }}" class="macho-primary-action">New ticket</a>
                @endcan
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('support.partials.flash')

            <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
                <x-ui.stat-card label="Active" :value="number_format($summary['active'])" hint="Open, in progress or waiting" :href="route('tickets.index', $scope + ['status' => 'active'])" />
                <x-ui.stat-card label="Overdue" :value="number_format($summary['overdue'])" hint="Past their due date" :href="route('tickets.index', $scope + ['status' => 'overdue'])" />
                <x-ui.stat-card label="Unassigned" :value="number_format($summary['unassigned'])" hint="Active with no assignee" :href="route('tickets.index', $scope + ['status' => 'active', 'assignee' => 'none'])" />
                <x-ui.stat-card label="Assigned to me" :value="number_format($summary['mine'])" hint="Your active tickets" :href="route('tickets.index', $scope + ['status' => 'active', 'assignee' => 'me'])" />
            </div>

            <x-ui.card>
                <form method="GET" action="{{ route('tickets.index') }}" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4 lg:items-end">
                    @if ($subscriber)
                        <input type="hidden" name="subscriber_id" value="{{ $subscriber->id }}">
                        <p class="text-sm text-slate-700 sm:col-span-2 lg:col-span-4">Showing tickets for <strong>{{ $subscriber->name }}</strong> ({{ $subscriber->account_number }}){{ $subscriber->trashed() ? ', deleted' : '' }}.</p>
                    @endif
                    <div class="sm:col-span-2">
                        <x-input-label for="q" value="Search" />
                        <x-text-input id="q" name="q" type="search" class="mt-1 block w-full text-sm" :value="$filters['q'] ?? ''" placeholder="Ticket number, subject, subscriber or phone" />
                    </div>
                    <div>
                        <x-input-label for="status" value="Status" />
                        <select id="status" name="status" class="{{ $select }}">
                            <option value="">All statuses</option>
                            <option value="active" @selected(($filters['status'] ?? '') === 'active')>All active</option>
                            <option value="overdue" @selected(($filters['status'] ?? '') === 'overdue')>Overdue</option>
                            @foreach ($statuses as $status)
                                <option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ $label($status) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="priority" value="Priority" />
                        <select id="priority" name="priority" class="{{ $select }}">
                            <option value="">All priorities</option>
                            @foreach ($priorities as $priority)
                                <option value="{{ $priority->value }}" @selected(($filters['priority'] ?? '') === $priority->value)>{{ $label($priority) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="category" value="Category" />
                        <select id="category" name="category" class="{{ $select }}">
                            <option value="">All categories</option>
                            @foreach ($categories as $key => $name)
                                <option value="{{ $key }}" @selected((string) ($filters['category'] ?? '') === (string) $key)>{{ $name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="assignee" value="Assignee" />
                        <select id="assignee" name="assignee" class="{{ $select }}">
                            <option value="">Anyone</option>
                            <option value="me" @selected(($filters['assignee'] ?? '') === 'me')>Me</option>
                            <option value="none" @selected(($filters['assignee'] ?? '') === 'none')>Unassigned</option>
                            @foreach ($staff as $member)
                                <option value="{{ $member->id }}" @selected((string) ($filters['assignee'] ?? '') === (string) $member->id)>{{ $member->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="flex items-center gap-4 sm:col-span-2">
                        <x-primary-button>Apply filters</x-primary-button>
                        @if ($filtered)
                            <a href="{{ route('tickets.index') }}" class="macho-inline-link text-sm">Clear</a>
                        @endif
                    </div>
                </form>
            </x-ui.card>

            <x-ui.table-shell :title="$count($tickets->total())" :subtitle="'Times shown in '.$timezone">
                @if ($tickets->isEmpty())
                    @if ($filtered)
                        <x-ui.empty-state label="Tickets" title="No matching tickets" message="Try a different search or clear the filters." action="Clear filters" :href="route('tickets.index')" />
                    @elseif (auth()->user()->can('tickets.manage'))
                        <x-ui.empty-state label="Tickets" title="No tickets yet" message="Open a ticket to track a customer issue." action="New ticket" :href="$createUrl" />
                    @else
                        <x-ui.empty-state label="Tickets" title="No tickets yet" message="Support tickets will appear here." />
                    @endif
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>Ticket</th>
                                    <th>Subscriber</th>
                                    <th>Status</th>
                                    <th>Priority</th>
                                    <th>Assignee</th>
                                    <th>Due</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($tickets as $ticket)
                                    <tr @if ($ticket->isOverdue()) class="bg-red-50" data-overdue @endif>
                                        <td data-label="Ticket">
                                            <a href="{{ route('tickets.show', $ticket) }}" class="macho-inline-link break-words">{{ $ticket->subject }}</a>
                                            <div class="text-xs text-slate-500">{{ $ticket->number }} · {{ filled($ticket->category) ? ($categories[$ticket->category] ?? $ticket->category) : 'Uncategorized' }}</div>
                                        </td>
                                        <td data-label="Subscriber">@include('support.partials.subscriber', ['subscriber' => $ticket->subscriber])</td>
                                        <td data-label="Status">@include('support.partials.status')</td>
                                        <td data-label="Priority">@include('support.partials.priority')</td>
                                        <td data-label="Assignee">{{ $ticket->assignee?->name ?? 'Unassigned' }}</td>
                                        <td data-label="Due" class="whitespace-nowrap">
                                            @if ($ticket->isOverdue())
                                                <span class="font-bold text-red-700">{{ $when($ticket->due_at) }}</span>
                                                <div class="mt-1"><x-ui.status-badge status="failed">Overdue</x-ui.status-badge></div>
                                            @else
                                                {{ $when($ticket->due_at) ?? '—' }}
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-ui.pagination :items="$tickets" />
                @endif
            </x-ui.table-shell>
        </div>
    </div>
</x-app-layout>
