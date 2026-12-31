<?php

namespace App\Enums;

enum PaymentPurpose: string
{
    case Renewal = 'renewal';
    case Invoice = 'invoice';
    case Installation = 'installation';
    case Other = 'other';
}
