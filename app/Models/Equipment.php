<?php

namespace App\Models;

use App\Enums\EquipmentStatus;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Equipment extends Model
{
    use BelongsToAccount;

    protected $table = 'equipment';

    protected $fillable = [
        'account_id',
        'site_id',
        'subscriber_id',
        'name',
        'type',
        'status',
        'model',
        'serial_number',
        'mac_address',
        'supplier',
        'purchased_on',
        'warranty_ends_on',
        'price_minor',
        'paid_minor',
        'currency',
        'notes',
    ];

    protected $attributes = [
        'type' => 'other',
        'status' => 'in_stock',
        'price_minor' => 0,
        'paid_minor' => 0,
    ];

    protected function casts(): array
    {
        return [
            'price_minor' => 'integer',
            'paid_minor' => 'integer',
            'status' => EquipmentStatus::class,
            'purchased_on' => 'immutable_date',
            'warranty_ends_on' => 'immutable_date',
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'site_id');
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id');
    }
}
