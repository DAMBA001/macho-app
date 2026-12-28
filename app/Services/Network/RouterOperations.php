<?php

namespace App\Services\Network;

use App\Contracts\AuditLogger;
use App\Contracts\RouterClient;
use App\Enums\RouterConnectionStatus;
use App\Enums\RouterMode;
use App\Enums\RouterOperationStatus;
use App\Jobs\Network\RunRouterOperation;
use App\Models\RouterConnection;
use App\Models\RouterOperation;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Reboot, time sync and configuration backup, each run as a queued RouterOperation.
 */
class RouterOperations
{
    public const REBOOT = 'reboot';

    public const SYNC_TIME = 'sync_time';

    public const BACKUP = 'backup';

    public const KINDS = [self::REBOOT, self::SYNC_TIME, self::BACKUP];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly RouterClient $client,
        private readonly RouterBackups $backups,
        private readonly RouterHealth $health,
        private readonly AuditLogger $audit,
    ) {}

    public static function label(string $kind): string
    {
        return match ($kind) {
            self::REBOOT => 'Reboot',
            self::SYNC_TIME => 'Sync time',
            self::BACKUP => 'Configuration backup',
            OutageCompensation::OPERATION => 'Outage compensation',
            WireGuardRouterProvisioner::CONFIGURE_SERVICES => 'Configure services',
            default => ucfirst(str_replace('_', ' ', $kind)),
        };
    }

    public function queue(RouterConnection $connection, string $kind): RouterOperation
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new NetworkException('This router operation is not supported.');
        }

        $account = $this->tenant->account();

        $operation = DB::transaction(function () use ($connection, $kind, $account): RouterOperation {
            $stored = RouterConnection::query()
                ->where('account_id', $account->id)
                ->lockForUpdate()
                ->find($connection->getKey());

            if ($stored === null) {
                throw new NetworkException('This router connection is not available.');
            }

            $this->assertReady($stored, $kind);

            $busy = RouterOperation::query()
                ->where('mikrotik_device_id', $stored->mikrotik_device_id)
                ->whereIn('operation', [...self::KINDS, WireGuardRouterProvisioner::CONFIGURE_SERVICES])
                ->whereIn('status', [RouterOperationStatus::Queued->value, RouterOperationStatus::Running->value])
                ->exists();

            if ($busy) {
                throw new NetworkException('Another operation is already in progress for this router.');
            }

            $payload = ['setup' => self::setupKey($stored)];

            if ($kind === self::SYNC_TIME) {
                $payload['timezone'] = self::timezone($account->timezone);
            }

            $operation = RouterOperation::query()->create([
                'account_id' => $stored->account_id,
                'mikrotik_device_id' => $stored->mikrotik_device_id,
                'user_id' => Auth::guard('web')->id(),
                'operation' => $kind,
                'status' => RouterOperationStatus::Queued,
                'payload' => $payload,
            ]);

            $this->audit->record("router.{$kind}_requested", $stored, context: ['operation_id' => $operation->id]);

            return $operation;
        });

        RunRouterOperation::dispatch((int) $operation->account_id, (int) $operation->id)->afterCommit();

        return $operation->refresh();
    }

    /** @return array<string, mixed> */
    public function perform(RouterOperation $operation, RouterConnection $connection): array
    {
        $kind = $operation->operation;
        $this->assertReady($connection, $kind);

        if (($operation->payload['setup'] ?? null) !== self::setupKey($connection)) {
            throw new NetworkException('The router connection was reset.');
        }

        return match ($kind) {
            self::REBOOT => $this->reboot($operation, $connection),
            self::SYNC_TIME => $this->syncTime($connection, self::timezone($operation->payload['timezone'] ?? null)),
            self::BACKUP => $this->backup($connection),
            default => throw new NetworkException('This router operation is not supported.'),
        };
    }

    public static function setupKey(RouterConnection $connection): string
    {
        return hash('sha256', $connection->id.':'.$connection->tunnel_public_key);
    }

    public static function timezone(?string $timezone): string
    {
        foreach ([$timezone, config('billing.defaults.timezone')] as $candidate) {
            if (is_string($candidate) && in_array($candidate, timezone_identifiers_list(), true)) {
                return $candidate;
            }
        }

        return 'UTC';
    }

    private function assertReady(RouterConnection $connection, string $kind): void
    {
        if ($kind !== self::BACKUP && $connection->mode !== RouterMode::Managed) {
            throw new NetworkException('Switch this router to managed mode to '.($kind === self::REBOOT ? 'reboot it.' : 'sync its time.'));
        }

        if ($connection->setup_token_hash !== null || $connection->status !== RouterConnectionStatus::Online) {
            throw new NetworkException('The router must be online over the tunnel.');
        }
    }

    /** @return array<string, mixed> */
    private function reboot(RouterOperation $operation, RouterConnection $connection): array
    {
        $maxAge = max(1, (int) config('network.operations.reboot_max_age_minutes', 10));

        if ($operation->created_at !== null && $operation->created_at->lt(now()->subMinutes($maxAge))) {
            throw new NetworkException("The reboot waited more than {$maxAge} minutes and was cancelled.");
        }

        try {
            $this->client->execute($connection, '/system/reboot');
        } catch (NetworkException $exception) {
            if (str_contains($exception->getMessage(), 'not enough permissions')) {
                throw new NetworkException('The router does not allow reboots. Create and run a new managed setup command to grant it.');
            }

            throw $exception;
        }

        $this->health->forget($connection);

        return ['steps' => ['Reboot command accepted. The router will be unreachable for a short time.']];
    }

    /** @return array<string, mixed> */
    private function syncTime(RouterConnection $connection, string $timezone): array
    {
        $before = $this->client->execute($connection, '/system/clock/print')[0] ?? [];

        $this->client->execute($connection, '/system/clock/set', [
            'time-zone-autodetect' => false,
            'time-zone-name' => $timezone,
        ]);

        $now = CarbonImmutable::now($timezone);
        // RouterOS before 7.10 prints dates as jan/02/1970.
        $legacy = is_string($before['date'] ?? null) && str_contains($before['date'], '/');

        $this->client->execute($connection, '/system/clock/set', [
            'date' => $legacy ? strtolower($now->format('M/d/Y')) : $now->format('Y-m-d'),
            'time' => $now->format('H:i:s'),
        ]);

        $steps = [];

        if (isset($before['date'], $before['time'])) {
            $steps[] = 'Previous router clock: '.mb_substr($before['date'].' '.$before['time'], 0, 40).'.';
        }

        $steps[] = 'Clock set to '.$now->format('Y-m-d H:i:s')." ({$timezone}).";

        try {
            $ntp = $this->client->execute($connection, '/system/ntp/client/print')[0] ?? [];
            $changes = ['enabled' => true];
            $servers = trim((string) config('network.operations.ntp_servers'));

            if (blank($ntp['servers'] ?? null) && $servers !== '') {
                $changes['servers'] = $servers;
            }

            $this->client->execute($connection, '/system/ntp/client/set', $changes);
            $steps[] = 'NTP client enabled.';
        } catch (NetworkException $exception) {
            $steps[] = 'NTP client was left unchanged: '.$exception->getMessage();
        }

        return ['steps' => $steps, 'timezone' => $timezone];
    }

    /** @return array<string, mixed> */
    private function backup(RouterConnection $connection): array
    {
        $backup = $this->backups->create($connection);

        return [
            'steps' => ['Stored a configuration backup of '.number_format($backup->size_bytes / 1000, 1).' kB.'],
            'backup_id' => $backup->id,
        ];
    }
}
