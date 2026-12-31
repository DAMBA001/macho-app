<?php

namespace App\Enums;

enum PackageStatus: string
{
    case Live = 'live';
    case Hidden = 'hidden';
    case Off = 'off';
}
