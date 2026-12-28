<?php

namespace App\Enums;

enum IntegrationKind: string
{
    case Payment = 'payment';
    case Sms = 'sms';
    case Email = 'email';
    case Whatsapp = 'whatsapp';
}
