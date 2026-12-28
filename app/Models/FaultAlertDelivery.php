<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FaultAlertDelivery extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'site_id',
        'mikrotik_device_id',
        'network_fault_event_id',
        'fault_notification_rule_id',
        'event_id',
        'delivery_type',
        'status',
        'channel',
        'severity',
        'title',
        'message',
        'recipient',
        'suppression_reason',
        'sent_at',
        'failed_at',
        'error_message',
        'metadata_json',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'failed_at' => 'datetime',
        'metadata_json' => 'array',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function mikrotikDevice(): BelongsTo
    {
        return $this->belongsTo(MikrotikDevice::class);
    }

    public function networkFaultEvent(): BelongsTo
    {
        return $this->belongsTo(NetworkFaultEvent::class);
    }

    public function faultNotificationRule(): BelongsTo
    {
        return $this->belongsTo(FaultNotificationRule::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
