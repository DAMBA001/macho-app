<?php

namespace App\Enums;

enum RouterMode: string
{
    case ReadOnly = 'read_only';
    case Managed = 'managed';
}
