<?php

namespace App\Data;

use App\Support\Money;

final readonly class InvoiceLine
{
    public function __construct(
        public string $description,
        public Money $unitPrice,
        public int $quantity = 1,
    ) {}
}
