@php
    $select = 'mt-1 block w-full text-sm';
    $when = fn ($date) => $date?->setTimezone($timezone)->format('j M Y, H:i');
    $label = fn ($enum) => ucfirst(str_replace('_', ' ', $enum->value));
    $max = (int) config('support.max_text');
    $ticketErrors = $errors->getBag('ticket');
    $commentErrors = $errors->getBag('comment');
    $value = function (string $field, $current) use ($ticketErrors) {
        $old = $ticketErrors->any() ? old($field, $current) : $current;

        return is_scalar($old) ? (string) $old : '';
    };
    $commentValue = fn (string $field, string $default = '') => $commentErrors->any() && is_scalar(old($field)) ? (string) old($field) : $default;
    $visibility = $commentValue('visibility', $ticket->subscriber ? 'public' : 'internal');
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="min-w-0">
                <p class="macho-section-title">Ticket {{ $ticket->number }}</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight break-words">{{ $ticket->subject }}</h2>
                <p class="mt-2 text-sm">Opened {{ $when($ticket->created_at) }} via {{ $ticket->source }}.</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('tickets.index') }}" class="macho-dark-action">All tickets</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('support.partials.flash')

            @if ($ticket->isOverdue())
                <x-ui.alert-banner tone="danger" data-overdue>This ticket is overdue. It was due {{ $when($ticket->due_at) }}.</x-ui.alert-banner>
            @endif

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <div class="space-y-6 lg:col-span-2 min-w-0">
                    <x-ui.card title="Details" :subtitle="'Times shown in '.$timezone">
                        <div class="mb-5 flex flex-wrap gap-2">
                            @include('support.partials.status')
                            @include('support.partials.priority')
                        </div>
                        <dl class="grid gap-4 text-sm sm:grid-cols-2">
                            <div class="min-w-0">
                                <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Subscriber</dt>
                                <dd class="mt-1 break-words">@include('support.partials.subscriber', ['subscriber' => $ticket->subscriber])</dd>
                            </div>
                            @foreach ([
                                'Category' => filled($ticket->category) ? ($categories[$ticket->category] ?? $ticket->category) : 'Uncategorized',
                                'Assignee' => $ticket->assignee?->name ?? 'Unassigned',
                                'Due' => $when($ticket->due_at) ?? 'No due date',
                            ] as $name => $fact)
                                <div class="min-w-0">
                                    <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ $name }}</dt>
                                    <dd @class(['mt-1 break-words', 'font-bold text-red-700' => $name === 'Due' && $ticket->isOverdue(), 'text-slate-900' => ! ($name === 'Due' && $ticket->isOverdue())])>{{ $fact }}</dd>
                                </div>
                            @endforeach
                            @if ($ticket->resolved_at)
                                <div class="min-w-0">
                                    <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Resolved</dt>
                                    <dd class="mt-1 text-slate-900">{{ $when($ticket->resolved_at) }}</dd>
                                </div>
                            @endif
                        </dl>
                        <div class="mt-5 border-t border-slate-100 pt-4">
                            <h4 class="text-xs font-bold uppercase tracking-wide text-slate-500">Description</h4>
                            <p class="mt-2 whitespace-pre-line break-words text-sm text-slate-700">{{ $ticket->description ?: 'No description.' }}</p>
                        </div>
                        @if ($ticket->resolution)
                            <div class="mt-4 rounded-xl border border-emerald-200 bg-emerald-50 p-4">
                                <h4 class="text-xs font-bold uppercase tracking-wide text-emerald-800">Resolution</h4>
                                <p class="mt-2 whitespace-pre-line break-words text-sm text-emerald-900">{{ $ticket->resolution }}</p>
                            </div>
                        @endif
                    </x-ui.card>

                    <x-ui.card title="Conversation" subtitle="Public replies are visible to the subscriber. Internal notes stay with staff.">
                        @forelse ($ticket->comments as $comment)
                            <article @class([
                                'mb-4 rounded-xl border p-4',
                                'border-amber-200 bg-amber-50' => $comment->is_internal,
                                'border-slate-200 bg-white' => ! $comment->is_internal,
                            ]) data-comment="{{ $comment->is_internal ? 'internal' : 'public' }}">
                                <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500">
                                    <span class="font-bold text-slate-900">
                                        @if ($comment->subscriber)
                                            {{ $comment->subscriber->name }} (subscriber)
                                        @else
                                            {{ $comment->user?->name ?? 'Staff' }}
                                        @endif
                                    </span>
                                    <span class="flex items-center gap-2">
                                        <x-ui.status-badge :status="$comment->is_internal ? 'warning' : 'unknown'">{{ $comment->is_internal ? 'Internal' : 'Public' }}</x-ui.status-badge>
                                        {{ $when($comment->created_at) }}
                                    </span>
                                </div>
                                <p class="mt-2 whitespace-pre-line break-words text-sm text-slate-800">{{ $comment->body }}</p>
                            </article>
                        @empty
                            <p class="mb-4 text-sm text-slate-500">No comments yet.</p>
                        @endforelse

                        @can('tickets.manage')
                            <form method="POST" action="{{ route('tickets.comments.store', $ticket) }}" class="space-y-3 border-t border-slate-100 pt-4">
                                @csrf
                                <div>
                                    <x-input-label for="body" value="Add a comment" />
                                    <textarea id="body" name="body" rows="4" maxlength="{{ $max }}" required class="mt-1 block w-full">{{ $commentValue('body') }}</textarea>
                                    <x-input-error :messages="$commentErrors->get('body')" class="mt-2" />
                                </div>
                                <div class="sm:max-w-sm">
                                    <x-input-label for="visibility" value="Who can see it" />
                                    <select id="visibility" name="visibility" class="{{ $select }}" required>
                                        <option value="public" @selected($visibility === 'public')>Public reply, visible to the subscriber</option>
                                        <option value="internal" @selected($visibility === 'internal')>Internal note, staff only</option>
                                    </select>
                                    <x-input-error :messages="$commentErrors->get('visibility')" class="mt-2" />
                                </div>
                                <x-primary-button>Add comment</x-primary-button>
                            </form>
                        @endcan
                    </x-ui.card>
                </div>

                @can('tickets.manage')
                    <div class="min-w-0">
                        <x-ui.card title="Update ticket">
                            <form method="POST" action="{{ route('tickets.update', $ticket) }}" class="space-y-4">
                                @csrf
                                @method('PUT')
                                <div>
                                    <x-input-label for="status" value="Status" />
                                    <select id="status" name="status" class="{{ $select }}" required>
                                        @foreach ($statuses as $status)
                                            <option value="{{ $status->value }}" @selected($value('status', $ticket->status->value) === $status->value)>{{ $label($status) }}</option>
                                        @endforeach
                                    </select>
                                    <x-input-error :messages="$ticketErrors->get('status')" class="mt-2" />
                                </div>
                                <div>
                                    <x-input-label for="priority" value="Priority" />
                                    <select id="priority" name="priority" class="{{ $select }}" required>
                                        @foreach ($priorities as $priority)
                                            <option value="{{ $priority->value }}" @selected($value('priority', $ticket->priority->value) === $priority->value)>{{ $label($priority) }}</option>
                                        @endforeach
                                    </select>
                                    <x-input-error :messages="$ticketErrors->get('priority')" class="mt-2" />
                                </div>
                                <div>
                                    <x-input-label for="category" value="Category" />
                                    <select id="category" name="category" class="{{ $select }}">
                                        <option value="">Uncategorized</option>
                                        @foreach ($categories as $key => $name)
                                            <option value="{{ $key }}" @selected($value('category', $ticket->category) === (string) $key)>{{ $name }}</option>
                                        @endforeach
                                    </select>
                                    <x-input-error :messages="$ticketErrors->get('category')" class="mt-2" />
                                </div>
                                <div>
                                    <x-input-label for="assigned_to" value="Assignee" />
                                    <select id="assigned_to" name="assigned_to" class="{{ $select }}">
                                        <option value="">Unassigned</option>
                                        @foreach ($staff as $member)
                                            <option value="{{ $member->id }}" @selected($value('assigned_to', $ticket->assigned_to) === (string) $member->id)>{{ $member->name }}{{ $member->isActiveStaff() ? '' : ' (inactive)' }}</option>
                                        @endforeach
                                    </select>
                                    <x-input-error :messages="$ticketErrors->get('assigned_to')" class="mt-2" />
                                </div>
                                <div>
                                    <x-input-label for="due_at" value="Due date" />
                                    <x-text-input id="due_at" name="due_at" type="datetime-local" class="mt-1 block w-full text-sm" :value="$value('due_at', $ticket->due_at?->setTimezone($timezone)->format('Y-m-d\TH:i'))" />
                                    <p class="macho-form-help">In {{ $timezone }}.</p>
                                    <x-input-error :messages="$ticketErrors->get('due_at')" class="mt-2" />
                                </div>
                                <div>
                                    <x-input-label for="resolution" value="Resolution" />
                                    <textarea id="resolution" name="resolution" rows="4" maxlength="{{ $max }}" class="mt-1 block w-full text-sm">{{ $value('resolution', $ticket->resolution) }}</textarea>
                                    <p class="macho-form-help">Required to resolve the ticket.</p>
                                    <x-input-error :messages="$ticketErrors->get('resolution')" class="mt-2" />
                                </div>
                                <x-primary-button>Save changes</x-primary-button>
                            </form>
                        </x-ui.card>
                    </div>
                @endcan
            </div>
        </div>
    </div>
</x-app-layout>
