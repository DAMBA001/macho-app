<?php

namespace App\Enums;

enum SubscriberStatus: string
{
    case Active = 'active';
    case Paused = 'paused';
    case Blocked = 'blocked';
}
