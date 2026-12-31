<?php

namespace App\Enums;

enum VoucherStatus: string
{
    case Unused = 'unused';
    case Redeemed = 'redeemed';
    case Expired = 'expired';
    case Void = 'void';
}
