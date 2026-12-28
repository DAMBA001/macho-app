<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class MikrotikDevice extends Model
{
    protected $fillable = [
        'account_id',
        'site_id',
        'name',
        'host',
        'ssh_port',
        'username',
        'encrypted_password',
        'connection_type',
        'routeros_version',
        'board_name',
        'router_identity',
        'gateway_mac',
        'status',
        'last_seen_at',
        'last_scan_at',
        'monitoring_enabled',
        'scan_interval_minutes',
        'last_scheduled_scan_at',
        'next_scheduled_scan_at',
        'push_token_hash',
        'push_token_last_rotated_at',
        'last_push_seen_at',
        'last_push_ip',
        'push_enabled',
        'pull_monitoring_enabled',
        'pull_monitoring_interval_minutes',
        'pull_monitoring_last_run_at',
        'pull_monitoring_next_run_at',
        'pull_monitoring_last_status',
        'pull_monitoring_last_error',
        'pull_monitoring_consecutive_failures',
        'ssh_host_key',
    ];

    protected $hidden = [
        'username',
        'encrypted_password',
        'push_token_hash',
    ];

    protected $casts = [
        // 'encrypted' cast = auto encrypt on save, auto decrypt on read
        // The database stores ciphertext. Your code sees plain text.
        'encrypted_password' => 'encrypted',
        'monitoring_enabled' => 'boolean',
        'push_enabled' => 'boolean',
        'pull_monitoring_enabled' => 'boolean',
        'last_seen_at'       => 'datetime',
        'last_scan_at'       => 'datetime',
        'last_scheduled_scan_at' => 'datetime',
        'next_scheduled_scan_at' => 'datetime',
        'push_token_last_rotated_at' => 'datetime',
        'last_push_seen_at' => 'datetime',
        'pull_monitoring_last_run_at' => 'datetime',
        'pull_monitoring_next_run_at' => 'datetime',
    ];

    // ── RELATIONSHIPS ──────────────────────────────────────────

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function routerConnection(): HasOne
    {
        return $this->hasOne(RouterConnection::class);
    }

    public function networkSessions(): HasMany
    {
        return $this->hasMany(NetworkSession::class);
    }

    public function subscribers(): HasMany
    {
        return $this->hasMany(Subscriber::class);
    }

    public function scanResults(): HasMany
    {
        return $this->hasMany(ScanResult::class);
    }

    public function latestScanResult(): HasOne
    {
        return $this->hasOne(ScanResult::class)->latestOfMany();
    }

    public function gatewayHealthRecords(): HasMany
    {
        return $this->hasMany(GatewayHealth::class);
    }

    public function deviceObservations(): HasMany
    {
        return $this->hasMany(DeviceObservation::class);
    }

    public function pushSnapshots(): HasMany
    {
        return $this->hasMany(MikrotikPushSnapshot::class);
    }

    public function latestPushSnapshot(): HasOne
    {
        return $this->hasOne(MikrotikPushSnapshot::class)->latestOfMany('received_at');
    }

    public function pullMonitoringRuns(): HasMany
    {
        return $this->hasMany(MikrotikPullMonitoringRun::class);
    }

    public function latestPullMonitoringRun(): HasOne
    {
        return $this->hasOne(MikrotikPullMonitoringRun::class)->latestOfMany('started_at');
    }

    public function networkFaultEvents(): HasMany
    {
        return $this->hasMany(NetworkFaultEvent::class);
    }

    public function faultNotificationRules(): HasMany
    {
        return $this->hasMany(FaultNotificationRule::class);
    }

    public function faultAlertDeliveries(): HasMany
    {
        return $this->hasMany(FaultAlertDelivery::class);
    }

    public function pushMonitoringFieldTrials(): HasMany
    {
        return $this->hasMany(PushMonitoringFieldTrial::class);
    }

    public function accessPoints(): HasMany
    {
        return $this->hasMany(AccessPoint::class);
    }

    public function chains(): HasMany
    {
        return $this->hasMany(Chain::class);
    }

    public function fingerprint(): HasOne
    {
        return $this->hasOne(MikrotikFingerprint::class, 'first_mikrotik_device_id');
    }

    // ── HELPERS ────────────────────────────────────────────────

    /**
     * Is this device currently considered online?
     */
    public function isOnline(): bool
    {
        return $this->status === 'online';
    }

    /**
     * Safe: get the decrypted password for use in SSH connection.
     * The 'encrypted' cast handles decryption automatically.
     * We only call this inside the Python scanner launcher.
     */
    public function getDecryptedPassword(): ?string
    {
        return $this->encrypted_password;
    }
}
