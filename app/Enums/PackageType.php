<?php

namespace App\Enums;

enum PackageType: string
{
    case Hotspot = 'hotspot';
    case Pppoe = 'pppoe';
    case DataBundle = 'data_bundle';
    case Trial = 'trial';
    case Tv = 'tv';

    public function supports(SubscriberType $subscriber): bool
    {
        return match ($subscriber) {
            SubscriberType::Pppoe => $this === self::Pppoe,
            SubscriberType::Hotspot, SubscriberType::Binding => $this !== self::Pppoe,
        };
    }
}
