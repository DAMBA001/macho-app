<?php

namespace App\Services\Payments;

use RuntimeException;

/**
 * A payment provider call that failed. When $definitive is true the provider
 * refused the request, so no money can have been collected.
 */
class GatewayException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $definitive = false)
    {
        parent::__construct($message);
    }
}
