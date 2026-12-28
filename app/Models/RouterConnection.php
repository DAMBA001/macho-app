<?php

namespace App\Models;

use App\Enums\RouterConnectionStatus;
use App\Enums\RouterMode;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RouterConnection extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'mikrotik_device_id',
        'mode',
        'status',
        'tunnel_type',
        'tunnel_ip',
        'tunnel_public_key',
        'tunnel_private_key',
        'api_username',
        'api_password',
        'api_port',
        'radius_secret',
        'setup_token_hash',
        'setup_token_expires_at',
        'pppoe_enabled',
        'hotspot_enabled',
        'service_ports',
        'service_subnet',
        'provisioned_at',
        'last_handshake_at',
        'last_error',
    ];

    protected $hidden = [
        'tunnel_private_key',
        'api_username',
        'api_password',
        'radius_secret',
        'setup_token_hash',
    ];

    protected $attributes = [
        'mode' => 'read_only',
        'status' => 'pending',
        'tunnel_type' => 'wireguard',
        'api_port' => 8728,
        'pppoe_enabled' => false,
        'hotspot_enabled' => false,
    ];

    protected function casts(): array
    {
        return [
            'api_port' => 'integer',
            'service_ports' => 'array',
            'mode' => RouterMode::class,
            'status' => RouterConnectionStatus::class,
            'tunnel_private_key' => 'encrypted',
            'api_password' => 'encrypted',
            'radius_secret' => 'encrypted',
            'setup_token_expires_at' => 'immutable_datetime',
            'pppoe_enabled' => 'boolean',
            'hotspot_enabled' => 'boolean',
            'provisioned_at' => 'immutable_datetime',
            'last_handshake_at' => 'immutable_datetime',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(MikrotikDevice::class, 'mikrotik_device_id');
    }
}
