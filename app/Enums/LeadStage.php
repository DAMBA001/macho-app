<?php

namespace App\Enums;

enum LeadStage: string
{
    case New = 'new';
    case Contacted = 'contacted';
    case Qualified = 'qualified';
    case Survey = 'survey';
    case Converted = 'converted';
    case Lost = 'lost';
}
