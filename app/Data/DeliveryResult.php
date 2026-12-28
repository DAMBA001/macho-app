<?php

namespace App\Data;

use App\Enums\MessageStatus;

final readonly class DeliveryResult
{
    public function __construct(
        public MessageStatus $status,
        public ?string $providerReference = null,
        public ?int $costMinor = null,
        public ?string $error = null,
    ) {}
}
