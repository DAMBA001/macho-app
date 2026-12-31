<?php

namespace App\Enums;

enum LedgerEntryType: string
{
    case Payment = 'payment';
    case Reversal = 'reversal';
    case Adjustment = 'adjustment';
}
