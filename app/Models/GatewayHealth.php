<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GatewayHealth extends Model
{
    use BelongsToAccount;

    protected $table = 'gateway_health';
    protected $fillable = [
        'account_id',
        'site_id',
        'mikrotik_device_id',
        'scan_result_id',
        'status',
        'cpu_usage_percent',
        'memory_total',
        'memory_free',
        'memory_used_percent',
        'uptime',
        'routeros_version',
        'board_name',
        'router_identity',
        'dhcp_lease_count',
        'arp_count',
        'interface_count',
    ];

    // ── RELATIONSHIPS ──────────────────────────────────────────

    public function scanResult(): BelongsTo
    {
        return $this->belongsTo(ScanResult::class);
    }

    public function mikrotikDevice(): BelongsTo
    {
        return $this->belongsTo(MikrotikDevice::class);
    }

    // ── HELPERS ────────────────────────────────────────────────

    /**
     * Calculate memory used percentage from raw bytes.
     * Returns 0-100 integer.
     */
    public function calculateMemoryUsedPercent(): int
    {
        if (!$this->memory_total || $this->memory_total === 0) {
            return 0;
        }
        $used = $this->memory_total - $this->memory_free;
        return (int) round(($used / $this->memory_total) * 100);
    }

    /**
     * Is CPU usage considered high? (above 80%)
     */
    public function isCpuHigh(): bool
    {
        return ($this->cpu_usage_percent ?? 0) >= 80;
    }

    /**
     * Is memory usage considered high? (above 85%)
     */
    public function isMemoryHigh(): bool
    {
        return ($this->memory_used_percent ?? 0) >= 85;
    }
}
