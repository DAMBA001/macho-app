<?php

namespace App\Http\Controllers\Support;

use App\Contracts\TicketService;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Http\Controllers\Controller;
use App\Models\Subscriber;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Support\SupportWorkspace;
use App\Services\Support\TicketManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TicketController extends Controller
{
    public function __construct(
        private readonly TicketService $tickets,
        private readonly TicketManager $manager,
        private readonly SupportWorkspace $workspace,
    ) {}

    public function index(Request $request): View
    {
        $account = $this->workspace->account();

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'overdue', ...array_column(TicketStatus::cases(), 'value')])],
            'priority' => ['nullable', Rule::enum(TicketPriority::class)],
            'category' => ['nullable', 'string', 'max:32'],
            'assignee' => ['nullable', 'regex:/^(me|none|[0-9]{1,18})$/'],
            'subscriber_id' => [...$this->workspace->idRules(), Rule::exists('subscribers', 'id')->where('account_id', $account->id)],
        ]);

        $assignee = $filters['assignee'] ?? null;

        if (filled($assignee) && ctype_digit($assignee) && ! User::query()->where('account_id', $account->id)->whereKey((int) $assignee)->exists()) {
            throw ValidationException::withMessages(['assignee' => 'Choose a staff member of this workspace.']);
        }

        $query = $this->filtered($filters, $request);

        $base = Ticket::query()->when(filled($filters['subscriber_id'] ?? null), fn (Builder $q) => $q->where('subscriber_id', $filters['subscriber_id']));

        return view('support.tickets.index', [
            'tickets' => $query->with(['subscriber', 'assignee'])->latest('id')->paginate((int) config('support.per_page'))->withQueryString(),
            'filters' => $filters,
            'subscriber' => filled($filters['subscriber_id'] ?? null) ? Subscriber::withTrashed()->find($filters['subscriber_id']) : null,
            'statuses' => TicketStatus::cases(),
            'priorities' => TicketPriority::cases(),
            'categories' => $this->categories(),
            'staff' => $this->workspace->staff($account),
            'summary' => [
                'active' => (clone $base)->active()->count(),
                'overdue' => (clone $base)->overdue()->count(),
                'unassigned' => (clone $base)->active()->whereNull('assigned_to')->count(),
                'mine' => (clone $base)->active()->where('assigned_to', $request->user()->id)->count(),
            ],
            'timezone' => $this->workspace->timezone($account),
        ]);
    }

    public function create(Request $request): View
    {
        $account = $this->workspace->account();

        $data = $request->validate([
            'subscriber_id' => [...$this->workspace->idRules(), Rule::exists('subscribers', 'id')->where('account_id', $account->id)->whereNull('deleted_at')],
        ]);

        $selectedId = $request->old('subscriber_id', $data['subscriber_id'] ?? null);
        $selected = is_numeric($selectedId) && strlen((string) $selectedId) <= 18 ? Subscriber::query()->find((int) $selectedId) : null;

        return view('support.tickets.create', [
            'selected' => $selected,
            'subscribers' => $this->workspace->subscriberOptions($account, $selected),
            'priorities' => TicketPriority::cases(),
            'categories' => (array) config('support.tickets.categories'),
            'staff' => $this->workspace->staff($account),
            'defaultDueDates' => (bool) config('support.tickets.default_due_dates'),
            'timezone' => $this->workspace->timezone($account),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $account = $this->workspace->account();

        $data = $request->validate([
            'subscriber_id' => $this->workspace->idRules(),
            'due_at' => $this->workspace->localDateRules(),
        ]);

        $subscriber = filled($data['subscriber_id'] ?? null) ? $this->workspace->subscriber($account, $data['subscriber_id']) : null;

        $attributes = $request->only(['subject', 'description', 'category', 'priority', 'assigned_to']);
        $attributes['due_at'] = $this->workspace->fromLocal($account, $data['due_at'] ?? null);

        $ticket = $this->tickets->open($attributes, $subscriber, 'console');

        return redirect()->route('tickets.show', $ticket)->with('success', "Ticket {$ticket->number} opened.");
    }

    public function show(Ticket $ticket): View
    {
        $account = $this->workspace->account();

        $ticket->load(['subscriber', 'assignee', 'comments' => fn ($comments) => $comments->with(['user', 'subscriber'])->orderBy('id')]);

        $categories = (array) config('support.tickets.categories');

        if (filled($ticket->category) && ! array_key_exists($ticket->category, $categories)) {
            $categories[$ticket->category] = $ticket->category;
        }

        return view('support.tickets.show', [
            'ticket' => $ticket,
            'statuses' => TicketStatus::cases(),
            'priorities' => TicketPriority::cases(),
            'categories' => $categories,
            'staff' => $this->workspace->staff($account, $ticket->assignee),
            'timezone' => $this->workspace->timezone($account),
        ]);
    }

    public function update(Request $request, Ticket $ticket): RedirectResponse
    {
        $account = $this->workspace->account();

        try {
            $data = $request->validate(['due_at' => $this->workspace->localDateRules()]);
            $attributes = $request->only(['status', 'priority', 'category', 'assigned_to', 'resolution']);

            if ($request->has('due_at')) {
                $attributes['due_at'] = $this->workspace->fromLocal($account, $data['due_at'] ?? null, $ticket->due_at);
            }

            $this->manager->update($ticket, $attributes);
        } catch (ValidationException $e) {
            return redirect()->route('tickets.show', $ticket)
                ->withErrors($e->errors(), 'ticket')
                ->withInput($request->only(['status', 'priority', 'category', 'assigned_to', 'due_at', 'resolution']));
        }

        return redirect()->route('tickets.show', $ticket)->with('success', "Ticket {$ticket->number} updated.");
    }

    public function comment(Request $request, Ticket $ticket): RedirectResponse
    {
        try {
            $data = $request->validate([
                'body' => ['required', 'string', 'max:'.config('support.max_text')],
                'visibility' => ['required', Rule::in(['public', 'internal'])],
            ], [
                'body.required' => 'Write a message first.',
            ]);

            $internal = $data['visibility'] === 'internal';
            $this->manager->comment($ticket, $request->user(), $data['body'], $internal);
        } catch (ValidationException $e) {
            return redirect()->route('tickets.show', $ticket)
                ->withErrors($e->errors(), 'comment')
                ->withInput($request->only(['body', 'visibility']));
        }

        return redirect()->route('tickets.show', $ticket)->with('success', $internal ? 'Internal note added.' : 'Reply added.');
    }

    private function filtered(array $filters, Request $request): Builder
    {
        $query = Ticket::query();
        $status = $filters['status'] ?? null;

        match ($status) {
            null, '' => null,
            'active' => $query->active(),
            'overdue' => $query->overdue(),
            default => $query->where('status', $status),
        };

        foreach (['priority', 'category', 'subscriber_id'] as $field) {
            if (filled($filters[$field] ?? null)) {
                $query->where($field, $filters[$field]);
            }
        }

        $assignee = $filters['assignee'] ?? null;

        if ($assignee === 'me') {
            $query->where('assigned_to', $request->user()->id);
        } elseif ($assignee === 'none') {
            $query->whereNull('assigned_to');
        } elseif (filled($assignee)) {
            $query->where('assigned_to', (int) $assignee);
        }

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $term = $this->workspace->searchTerm($search);

            $query->where(function (Builder $query) use ($term) {
                $query->whereRaw("LOWER(tickets.number) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(tickets.subject) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereHas('subscriber', function (Builder $subscriber) use ($term) {
                        $subscriber->where(function (Builder $subscriber) use ($term) {
                            foreach (['name', 'account_number', 'username', 'phone'] as $column) {
                                $subscriber->orWhereRaw("LOWER(subscribers.{$column}) LIKE ? ESCAPE '!'", [$term]);
                            }
                        });
                    });
            });
        }

        return $query;
    }

    /** @return array<string, string> */
    private function categories(): array
    {
        $categories = (array) config('support.tickets.categories');

        $used = Ticket::query()->whereNotNull('category')->distinct()->orderBy('category')->limit(100)->pluck('category');

        foreach ($used as $category) {
            $categories[$category] ??= $category;
        }

        return $categories;
    }
}
