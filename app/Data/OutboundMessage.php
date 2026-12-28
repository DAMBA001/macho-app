<?php

namespace App\Data;

use App\Enums\MessageChannel;
use App\Enums\MessageEvent;
use App\Models\Subscriber;

final readonly class OutboundMessage
{
    public function __construct(
        public MessageChannel $channel,
        public string $recipient,
        public string $body,
        public ?string $subject = null,
        public ?Subscriber $subscriber = null,
        public ?MessageEvent $event = null,
        public ?string $dedupeKey = null,
    ) {}
}
