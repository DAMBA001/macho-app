<?php

namespace App\Contracts;

use App\Models\Subscriber;
use App\Models\Ticket;
use App\Models\TicketComment;

interface TicketService
{
    /**
     * Open a ticket. Staff-only fields such as assigned_to and due_at are
     * ignored when $source is not console.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function open(array $attributes, ?Subscriber $subscriber = null, string $source = 'console'): Ticket;

    /** Add a reply from the subscriber who owns the ticket. */
    public function replyAsSubscriber(Ticket $ticket, Subscriber $subscriber, string $body): TicketComment;
}
