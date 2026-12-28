<?php

namespace App\Enums;

enum SubscriberType: string
{
    case Hotspot = 'hotspot';
    case Pppoe = 'pppoe';
    case Binding = 'binding';
}
