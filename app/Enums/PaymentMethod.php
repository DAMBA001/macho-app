<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case MobileMoney = 'mobile_money';
    case Cash = 'cash';
    case Bank = 'bank';
    case Card = 'card';
    case Voucher = 'voucher';
    case Other = 'other';
}
