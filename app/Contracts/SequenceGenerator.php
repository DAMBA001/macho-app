<?php

namespace App\Contracts;

use App\Models\Account;

interface SequenceGenerator
{
    /** Return the next number in a named per-account sequence, such as INV-000042. */
    public function next(Account $account, string $name, string $prefix, int $padding = 6): string;
}
