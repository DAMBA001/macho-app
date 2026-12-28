<?php

namespace App\Services\Sessions;

final readonly class DisconnectReply
{
    public const SESSION_NOT_FOUND = 503;

    public function __construct(
        public bool $accepted,
        public ?int $errorCause = null,
    ) {}

    public function sessionGone(): bool
    {
        return ! $this->accepted && $this->errorCause === self::SESSION_NOT_FOUND;
    }
}
