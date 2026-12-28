<?php

namespace App\Data;

use App\Models\Package;
use Carbon\CarbonImmutable;

final readonly class VoucherBatchRequest
{
    public function __construct(
        public Package $package,
        public int $quantity,
        public int $length = 8,
        public ?string $prefix = null,
        public bool $numericOnly = false,
        public ?CarbonImmutable $expiresAt = null,
        public ?string $name = null,
    ) {}
}
