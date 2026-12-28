<?php

namespace App\Enums;

enum AuditSource: string
{
    case User = 'user';
    case System = 'system';
    case Api = 'api';
    case Portal = 'portal';
    case Ai = 'ai';
}
