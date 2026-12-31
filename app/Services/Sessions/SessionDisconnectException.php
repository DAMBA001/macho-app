<?php

namespace App\Services\Sessions;

use RuntimeException;

class SessionDisconnectException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $unreachable = false)
    {
        parent::__construct($message);
    }
}
