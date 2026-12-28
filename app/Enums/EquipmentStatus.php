<?php

namespace App\Enums;

enum EquipmentStatus: string
{
    case InStock = 'in_stock';
    case Assigned = 'assigned';
    case Returned = 'returned';
    case Damaged = 'damaged';
    case Sold = 'sold';
}
