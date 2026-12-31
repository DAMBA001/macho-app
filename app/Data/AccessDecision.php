<?php

namespace App\Data;

use App\Enums\AccessDenialReason;
use App\Models\Subscriber;

final readonly class AccessDecision
{
    public function __construct(
        public bool $accepted,
        public ?Subscriber $subscriber = null,
        public ?AccessDenialReason $reason = null,
        public array $attributes = [],
    ) {}

    public static function deny(AccessDenialReason $reason, ?Subscriber $subscriber = null): self
    {
        return new self(false, $subscriber, $reason);
    }
}
