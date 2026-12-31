<?php

namespace App\Enums;

enum MessageChannel: string
{
    case Sms = 'sms';
    case Email = 'email';
    case Whatsapp = 'whatsapp';
}
