<?php

namespace App\Contracts;

use App\Data\AccountingUpdate;
use App\Models\NetworkSession;

interface SessionAccounting
{
    /** Apply a Start, Interim-Update or Stop record. Repeated records are harmless. */
    public function record(AccountingUpdate $update): NetworkSession;

    /** Close sessions that stopped reporting. Returns how many were closed. */
    public function closeStale(): int;
}
