<?php

namespace App\Services\Network;

use App\Contracts\AuditLogger;
use App\Enums\AuditSource;
use App\Models\MikrotikDevice;
use App\Tenancy\TenantContext;

/**
 * Normalizes and pins the SSH host key stored on a router.
 */
class SshHostKey
{
    private const TYPES = [
        'ssh-ed25519',
        'ecdsa-sha2-nistp256',
        'ecdsa-sha2-nistp384',
        'ecdsa-sha2-nistp521',
        'ssh-rsa',
        'ssh-dss',
    ];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    public static function normalize(?string $value): ?string
    {
        $parts = preg_split('/\s+/', trim((string) $value)) ?: [];

        if (count($parts) < 2 || ! in_array($parts[0], self::TYPES, true)) {
            return null;
        }

        $blob = base64_decode($parts[1], true);

        if ($blob === false || strlen($blob) < 4) {
            return null;
        }

        $length = unpack('N', substr($blob, 0, 4))[1];

        if (substr($blob, 4, $length) !== $parts[0] || strlen($blob) <= 4 + $length) {
            return null;
        }

        return $parts[0].' '.base64_encode($blob);
    }

    public static function fingerprint(?string $value): ?string
    {
        $key = self::normalize($value);

        if ($key === null) {
            return null;
        }

        $blob = base64_decode(explode(' ', $key)[1], true);

        return 'SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    /**
     * Store the first observed key. Returns false when another key was pinned first.
     */
    public function pin(MikrotikDevice $device, string $key): bool
    {
        return $this->tenant->runAs((int) $device->account_id, function () use ($device, $key): bool {
            $updated = MikrotikDevice::query()
                ->whereKey($device->getKey())
                ->where('host', $device->host)
                ->where('ssh_port', $device->ssh_port)
                ->where(fn ($query) => $query->whereNull('ssh_host_key')->orWhere('ssh_host_key', ''))
                ->update(['ssh_host_key' => $key]);

            if ($updated === 1) {
                $device->forceFill(['ssh_host_key' => $key])->syncOriginalAttribute('ssh_host_key');
                $this->audit->record('router.ssh_host_key_pinned', $device, new: [
                    'fingerprint' => self::fingerprint($key),
                ], source: AuditSource::System);

                return true;
            }

            $current = MikrotikDevice::query()->whereKey($device->getKey())->value('ssh_host_key');

            if (self::normalize($current) !== $key) {
                return false;
            }

            $device->forceFill(['ssh_host_key' => $current])->syncOriginalAttribute('ssh_host_key');

            return true;
        });
    }

    public function reset(MikrotikDevice $device): void
    {
        $this->tenant->runAs((int) $device->account_id, function () use ($device): void {
            $previous = self::fingerprint($device->ssh_host_key);
            $device->forceFill(['ssh_host_key' => null])->save();
            $this->audit->record('router.ssh_host_key_reset', $device, old: ['fingerprint' => $previous]);
        });
    }
}
