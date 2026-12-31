<?php

namespace App\Services\Developer;

use RuntimeException;

class WebhookUrlException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable = false)
    {
        parent::__construct($message);
    }
}
