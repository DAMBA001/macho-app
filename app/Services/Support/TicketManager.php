<?php

namespace App\Services\Support;

use App\Contracts\AuditLogger;
use App\Contracts\SequenceGenerator;
use App\Contracts\TicketService;
use App\Enums\AuditSource;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\Account;
use App\Models\Subscriber;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TicketManager implements TicketService
{
    private const PUBLIC_FIELDS = ['subject', 'description', 'category'];

    private const STAFF_FIELDS = ['priority', 'assigned_to', 'due_at'];

    private const UPDATABLE = ['status', 'priority', 'category', 'assigned_to', 'due_at', 'resolution'];

    public function __construct(
        private readonly SupportWorkspace $workspace,
        private readonly AuditLogger $audit,
        private readonly SequenceGenerator $sequences,
    ) {}

    public function open(array $attributes, ?Subscriber $subscriber = null, string $source = 'console'): Ticket
    {
        $account = $this->workspace->account();
        $console = $source === 'console';

        if (! preg_match('/^[a-z][a-z0-9_]{0,15}$/D', $source)) {
            throw ValidationException::withMessages(['source' => 'The ticket source is not valid.']);
        }

        if ($subscriber !== null) {
            $subscriber = $this->liveSubscriber($account, $subscriber);
        } elseif (! $console) {
            throw ValidationException::withMessages(['subscriber_id' => 'A subscriber is required for this ticket.']);
        }

        $fields = $console ? [...self::PUBLIC_FIELDS, ...self::STAFF_FIELDS] : self::PUBLIC_FIELDS;
        $data = $this->workspace->normalize(Arr::only($attributes, $fields));

        Validator::make($data, [
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:'.config('support.max_text')],
            'category' => ['nullable', 'string', 'max:32'],
            'priority' => ['nullable', Rule::enum(TicketPriority::class)],
            'assigned_to' => $this->workspace->idRules(),
        ])->validate();

        $priority = TicketPriority::from($data['priority'] ?? TicketPriority::Normal->value);
        $dueAt = $this->workspace->date('due_at', $data['due_at'] ?? null);

        if ($dueAt === null && config('support.tickets.default_due_dates')) {
            $hours = (int) config('support.tickets.due_hours.'.$priority->value);
            $dueAt = $hours > 0 ? $this->workspace->now()->addHours($hours) : null;
        }

        $values = [
            'subscriber_id' => $subscriber?->id,
            'subject' => $data['subject'],
            'description' => $data['description'] ?? null,
            'category' => $this->category($data['category'] ?? null),
            'priority' => $priority,
            'assigned_to' => $this->workspace->assignee($account, $data['assigned_to'] ?? null),
            'due_at' => $dueAt,
            'source' => $source,
            'status' => TicketStatus::Open,
        ];

        return DB::transaction(function () use ($account, $values, $console, $source) {
            $ticket = new Ticket($values + ['number' => $this->nextNumber($account)]);
            $ticket->account_id = $account->id;
            $ticket->save();

            $this->audit->record(
                'ticket.opened',
                $ticket,
                [],
                $this->workspace->snapshot($ticket, ['number', 'subscriber_id', 'subject', 'category', 'priority', 'assigned_to', 'due_at', 'source']),
                [],
                $console ? null : $this->auditSource($source),
            );

            return $ticket;
        });
    }

    public function replyAsSubscriber(Ticket $ticket, Subscriber $subscriber, string $body): TicketComment
    {
        $account = $this->workspace->account();
        $body = $this->body($body);

        if (! $ticket->exists || (int) $ticket->account_id !== (int) $account->id) {
            throw ValidationException::withMessages(['ticket' => 'This ticket could not be found.']);
        }

        $subscriber = $this->liveSubscriber($account, $subscriber);

        return $this->locked($ticket, function (Ticket $locked) use ($account, $subscriber, $body) {
            if ($locked->subscriber_id === null || (int) $locked->subscriber_id !== (int) $subscriber->id) {
                throw ValidationException::withMessages(['ticket' => 'This ticket could not be found.']);
            }

            if ($locked->status === TicketStatus::Closed) {
                throw ValidationException::withMessages(['body' => 'This ticket is closed. Open a new ticket if you still need help.']);
            }

            $comment = $this->addComment($account, $locked, $body, false, null, $subscriber);

            $reopened = $locked->status === TicketStatus::Resolved;

            if ($reopened) {
                $locked->forceFill(['status' => TicketStatus::Open, 'resolved_at' => null])->save();
            }

            $this->audit->record('ticket.subscriber_replied', $locked, [], [], [
                'comment_id' => $comment->id,
                'subscriber_id' => $subscriber->id,
                'reopened' => $reopened,
            ], AuditSource::Portal);

            return $comment;
        });
    }

    /** @param  array<string, mixed>  $attributes */
    public function update(Ticket $ticket, array $attributes): Ticket
    {
        $data = $this->workspace->normalize(Arr::only($attributes, self::UPDATABLE));

        Validator::make($data, [
            'status' => ['sometimes', 'required', Rule::enum(TicketStatus::class)],
            'priority' => ['sometimes', 'required', Rule::enum(TicketPriority::class)],
            'category' => ['nullable', 'string', 'max:32'],
            'assigned_to' => $this->workspace->idRules(),
            'resolution' => ['nullable', 'string', 'max:'.config('support.max_text')],
        ])->validate();

        return $this->locked($ticket, function (Ticket $locked, Account $account) use ($data) {
            if (array_key_exists('category', $data)) {
                $data['category'] = $this->category($data['category']);
            }

            if (array_key_exists('assigned_to', $data)) {
                $data['assigned_to'] = $this->workspace->assignee($account, $data['assigned_to'], $locked->assigned_to === null ? null : (int) $locked->assigned_to);
            }

            if (array_key_exists('due_at', $data)) {
                $data['due_at'] = $this->workspace->date('due_at', $data['due_at']);
            }

            $status = isset($data['status']) ? TicketStatus::from($data['status']) : $locked->status;
            $resolution = array_key_exists('resolution', $data) ? $data['resolution'] : $locked->resolution;

            if ($status === TicketStatus::Resolved && blank($resolution)) {
                throw ValidationException::withMessages(['resolution' => 'Record a resolution before resolving this ticket.']);
            }

            $locked->fill($data);

            if ($locked->isActive()) {
                $locked->resolved_at = null;
            } elseif ($locked->resolved_at === null) {
                $locked->resolved_at = $this->workspace->now();
            }

            $changed = array_keys($locked->getDirty());

            if ($changed === []) {
                return $locked;
            }

            $old = $this->workspace->snapshot($locked, $changed, original: true);
            $locked->save();

            $this->audit->record('ticket.updated', $locked, $old, $this->workspace->snapshot($locked, $changed));

            return $locked;
        });
    }

    public function comment(Ticket $ticket, User $author, string $body, bool $internal): TicketComment
    {
        $body = $this->body($body);

        return $this->locked($ticket, function (Ticket $locked, Account $account) use ($author, $body, $internal) {
            if ((int) $author->account_id !== (int) $account->id || ! $author->isActiveStaff()) {
                throw ValidationException::withMessages(['body' => 'Only active staff of this workspace can comment.']);
            }

            $comment = $this->addComment($account, $locked, $body, $internal, $author, null);

            $this->audit->record('ticket.commented', $locked, [], ['is_internal' => $internal], ['comment_id' => $comment->id]);

            return $comment;
        });
    }

    public function categoryLabel(?string $category): string
    {
        if ($category === null || $category === '') {
            return 'Uncategorized';
        }

        return ((array) config('support.tickets.categories'))[$category] ?? $category;
    }

    private function category(?string $category): ?string
    {
        if ($category === null) {
            return null;
        }

        $needle = Str::lower($category);

        foreach ((array) config('support.tickets.categories') as $key => $label) {
            if ($needle === Str::lower((string) $key) || $needle === Str::lower((string) $label)) {
                return (string) $key;
            }
        }

        return $category;
    }

    private function body(string $body): string
    {
        $body = trim($body);
        $max = (int) config('support.max_text');

        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Write a message first.']);
        }

        if (mb_strlen($body) > $max) {
            throw ValidationException::withMessages(['body' => "Use {$max} characters or fewer."]);
        }

        return $body;
    }

    private function addComment(Account $account, Ticket $ticket, string $body, bool $internal, ?User $user, ?Subscriber $subscriber): TicketComment
    {
        $comment = new TicketComment([
            'ticket_id' => $ticket->id,
            'user_id' => $user?->id,
            'subscriber_id' => $subscriber?->id,
            'is_internal' => $internal,
            'body' => $body,
        ]);
        $comment->account_id = $account->id;
        $comment->save();

        $ticket->touch();

        return $comment;
    }

    private function liveSubscriber(Account $account, Subscriber $subscriber): Subscriber
    {
        if (! $subscriber->exists || (int) $subscriber->account_id !== (int) $account->id) {
            throw ValidationException::withMessages(['subscriber_id' => 'Choose a subscriber from this workspace.']);
        }

        return $this->workspace->subscriber($account, $subscriber->getKey());
    }

    private function nextNumber(Account $account): string
    {
        $config = config('support.tickets');

        do {
            $number = $this->sequences->next($account, $config['sequence'], $config['prefix'], (int) $config['padding']);
        } while (Ticket::query()->where('account_id', $account->id)->where('number', $number)->exists());

        return $number;
    }

    private function auditSource(string $source): AuditSource
    {
        return match ($source) {
            'portal', 'hotspot' => AuditSource::Portal,
            'api' => AuditSource::Api,
            default => AuditSource::System,
        };
    }

    private function locked(Ticket $ticket, Closure $callback): mixed
    {
        $account = $this->workspace->account();

        if (! $ticket->exists || (int) $ticket->account_id !== (int) $account->id) {
            throw (new ModelNotFoundException)->setModel(Ticket::class, [$ticket->getKey()]);
        }

        return DB::transaction(function () use ($ticket, $account, $callback) {
            $locked = Ticket::query()->where('account_id', $account->id)->whereKey($ticket->getKey())->lockForUpdate()->firstOrFail();

            return $callback($locked, $account);
        });
    }
}
