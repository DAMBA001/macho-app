<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MikrotikPushSnapshot extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'site_id',
        'mikrotik_device_id',
        'payload_json',
        'identity',
        'routeros_version',
        'model',
        'cpu_load',
        'free_memory',
        'total_memory',
        'captured_at',
        'source_ip',
        'received_at',
        'processed_at',
        'status',
        'observations_touched',
        'error_message',
    ];

    protected $casts = [
        'payload_json' => 'array',
        'captured_at' => 'datetime',
        'received_at' => 'datetime',
        'processed_at' => 'datetime',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function mikrotikDevice(): BelongsTo
    {
        return $this->belongsTo(MikrotikDevice::class);
    }

    public function networkFaultEvents(): HasMany
    {
        return $this->hasMany(NetworkFaultEvent::class);
    }
}
