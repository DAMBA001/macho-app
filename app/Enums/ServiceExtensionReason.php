<?php

namespace App\Enums;

enum ServiceExtensionReason: string
{
    case Payment = 'payment';
    case Voucher = 'voucher';
    case Manual = 'manual';
    case Compensation = 'compensation';
    case Reversal = 'reversal';
}
