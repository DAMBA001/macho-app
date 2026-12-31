<?php

namespace Tests\Feature\Portal;

use App\Contracts\TicketService;
use App\Enums\TicketStatus;
use App\Models\Subscriber;
use App\Models\Ticket;
use App\Models\TicketComment;
use Illuminate\Validation\ValidationException;

class FakeTicketService implements TicketService
{
    /** @var list<array{attributes: array<string, mixed>, source: string}> */
    public array $opened = [];

    public ?string $refuse = null;

    public function open(array $attributes, ?Subscriber $subscriber = null, string $source = 'console'): Ticket
    {
        if ($this->refuse !== null) {
            throw ValidationException::withMessages(['subject' => $this->refuse]);
        }

        $this->opened[] = ['attributes' => $attributes, 'source' => $source];

        return Ticket::query()->create([
            'subscriber_id' => $subscriber?->id,
            'number' => 'TKT-'.(Ticket::query()->count() + 1),
            'subject' => $attributes['subject'],
            'description' => $attributes['description'],
            'source' => $source,
        ]);
    }

    public function replyAsSubscriber(Ticket $ticket, Subscriber $subscriber, string $body): TicketComment
    {
        if ($this->refuse !== null) {
            throw ValidationException::withMessages(['body' => $this->refuse]);
        }

        if ($ticket->status === TicketStatus::Resolved) {
            $ticket->forceFill(['status' => TicketStatus::Open])->save();
        }

        return TicketComment::query()->create([
            'ticket_id' => $ticket->id,
            'subscriber_id' => $subscriber->id,
            'is_internal' => false,
            'body' => $body,
        ]);
    }
}
