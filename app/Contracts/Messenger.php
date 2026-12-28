<?php

namespace App\Contracts;

use App\Data\OutboundMessage;
use App\Enums\MessageEvent;
use App\Models\Message;
use App\Models\Subscriber;

interface Messenger
{
    /** Queue a message. A repeated dedupe key returns the existing message. */
    public function send(OutboundMessage $message): Message;

    /**
     * Queue the account's template for an event. Returns null when the
     * template is off or the subscriber has no recipient address.
     *
     * @param  array<string, scalar|null>  $variables
     */
    public function notify(Subscriber $subscriber, MessageEvent $event, array $variables = [], ?string $dedupeKey = null): ?Message;
}
