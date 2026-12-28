<?php

namespace App\Enums;

enum RouterConnectionStatus: string
{
    case Pending = 'pending';
    case Connecting = 'connecting';
    case Online = 'online';
    case Offline = 'offline';
    case Failed = 'failed';
}
