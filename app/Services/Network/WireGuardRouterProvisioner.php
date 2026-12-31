<?php

namespace App\Services\Network;

use App\Contracts\AuditLogger;
use App\Contracts\RouterProvisioner;
use App\Enums\AuditSource;
use App\Enums\RouterConnectionStatus;
use App\Enums\RouterMode;
use App\Enums\RouterOperationStatus;
use App\Jobs\Network\ConfigureRouterServices;
use App\Models\MikrotikDevice;
use App\Models\RouterConnection;
use App\Models\RouterOperation;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WireGuardRouterProvisioner implements RouterProvisioner
{
    public const CONFIGURE_SERVICES = 'configure_services';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly TunnelPeerManager $peers,
        private readonly TunnelAddressAllocator $addresses,
        private readonly RouterSetupScript $script,
        private readonly RouterServiceTemplates $templates,
        private readonly AuditLogger $audit,
    ) {}

    public function issueSetupCommand(MikrotikDevice $router, ?RouterMode $mode = null): string
    {
        $accountId = $this->tenant->require();

        if ((int) $router->account_id !== $accountId) {
            throw new NetworkException('This router is not available.');
        }

        $this->script->assertConfigured();
        $token = Str::random(48);
        $url = $this->setupUrl($token);
        $keys = WireGuardKeys::generate();
        $added = false;
        $removed = null;

        try {
            DB::transaction(function () use ($router, $mode, $accountId, $token, $keys, &$added, &$removed): void {
                $this->addresses->lock();

                $connection = RouterConnection::query()
                    ->where('account_id', $accountId)
                    ->where('mikrotik_device_id', $router->getKey())
                    ->lockForUpdate()
                    ->first();

                $reset = $connection !== null;
                $connection ??= new RouterConnection([
                    'account_id' => $accountId,
                    'mikrotik_device_id' => $router->getKey(),
                ]);

                $previousKey = $connection->tunnel_public_key;
                $previousIp = $connection->tunnel_ip;
                $tunnelIp = $this->addresses->isRouterAddress($connection->tunnel_ip)
                    ? $connection->tunnel_ip
                    : $this->addresses->next();

                $connection->fill([
                    'mode' => $mode ?? $connection->mode ?? RouterMode::ReadOnly,
                    'status' => RouterConnectionStatus::Pending,
                    'tunnel_type' => 'wireguard',
                    'tunnel_ip' => $tunnelIp,
                    'tunnel_public_key' => $keys['public'],
                    'tunnel_private_key' => $keys['private'],
                    'api_username' => 'macho-'.Str::lower(Str::random(10)),
                    'api_password' => Str::random(32),
                    'api_port' => (int) config('network.client.api_port', 8728),
                    'radius_secret' => Str::random(40),
                    'setup_token_hash' => self::hashToken($token),
                    'setup_token_expires_at' => now()->addMinutes(max(1, (int) config('network.setup.token_ttl_minutes', 15))),
                    'provisioned_at' => null,
                    'last_handshake_at' => null,
                    'last_error' => null,
                ])->save();

                $this->cancelQueuedOperations($connection, 'The router connection was reset.');

                $this->audit->record($reset ? 'router.setup_reset' : 'router.setup_issued', $connection, new: [
                    'mode' => $connection->mode->value,
                    'tunnel_ip' => $tunnelIp,
                ]);

                if ($previousKey !== null) {
                    $this->peers->removePeer($previousKey);
                    $removed = [$previousKey, $previousIp];
                }

                $this->peers->addPeer($keys['public'], $tunnelIp);
                $added = true;
            });
        } catch (\Throwable $exception) {
            if ($added) {
                rescue(fn () => $this->peers->removePeer($keys['public']), report: false);
            }

            if ($removed !== null && $removed[1] !== null) {
                rescue(fn () => $this->peers->addPeer($removed[0], $removed[1]), report: false);
            }

            throw $exception;
        }

        return $this->command($url);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Consume a setup token and return its script, or null when the token is unusable.
     */
    public function redeemSetupToken(string $token): ?string
    {
        $hash = self::hashToken($token);

        $match = $this->tenant->acrossAccounts(fn () => RouterConnection::query()
            ->where('setup_token_hash', $hash)
            ->first(['id', 'account_id']));

        if ($match === null) {
            return null;
        }

        return $this->tenant->runAs((int) $match->account_id, fn () => DB::transaction(function () use ($match, $hash): ?string {
            $connection = RouterConnection::query()->lockForUpdate()->find($match->id);

            if ($connection === null
                || $connection->setup_token_hash === null
                || ! hash_equals($connection->setup_token_hash, $hash)
                || $connection->setup_token_expires_at === null
                || $connection->setup_token_expires_at->isPast()) {
                return null;
            }

            $script = $this->script->generate($connection);

            $consumed = RouterConnection::query()
                ->whereKey($connection->id)
                ->where('setup_token_hash', $hash)
                ->update([
                    'setup_token_hash' => null,
                    'setup_token_expires_at' => null,
                    'tunnel_private_key' => null,
                    'status' => RouterConnectionStatus::Connecting->value,
                    'updated_at' => now(),
                ]);

            if ($consumed !== 1) {
                return null;
            }

            $this->audit->record('router.setup_downloaded', $connection, source: AuditSource::System);

            return $script;
        }));
    }

    public function configureServices(RouterConnection $connection, array $services, array $ports, ?string $subnet = null): RouterOperation
    {
        $payload = $this->templates->validate($services, $ports, $subnet ?? $connection->service_subnet);

        $operation = DB::transaction(function () use ($connection, $payload): RouterOperation {
            $stored = $this->lockOwned($connection);

            if ($stored->mode !== RouterMode::Managed) {
                throw new NetworkException('Switch this router to managed mode before configuring services.');
            }

            if ($stored->status !== RouterConnectionStatus::Online) {
                throw new NetworkException('The router must be online over the tunnel before services can be configured.');
            }

            $keepsOther = ($stored->pppoe_enabled && ! in_array('pppoe', $payload['services'], true))
                || ($stored->hotspot_enabled && ! in_array('hotspot', $payload['services'], true));

            if ($keepsOther && $stored->service_subnet !== null && $stored->service_subnet !== $payload['subnet']) {
                throw new NetworkException("Use the existing subnet {$stored->service_subnet}, or configure both services to change it.");
            }

            $busy = RouterOperation::query()
                ->where('mikrotik_device_id', $stored->mikrotik_device_id)
                ->where('operation', self::CONFIGURE_SERVICES)
                ->whereIn('status', [RouterOperationStatus::Queued->value, RouterOperationStatus::Running->value])
                ->exists();

            if ($busy) {
                throw new NetworkException('A service configuration is already in progress for this router.');
            }

            $rebooting = RouterOperation::query()
                ->where('mikrotik_device_id', $stored->mikrotik_device_id)
                ->where('operation', RouterOperations::REBOOT)
                ->whereIn('status', [RouterOperationStatus::Queued->value, RouterOperationStatus::Running->value])
                ->exists();

            if ($rebooting) {
                throw new NetworkException('Wait for the queued reboot before configuring services.');
            }

            $operation = RouterOperation::query()->create([
                'account_id' => $stored->account_id,
                'mikrotik_device_id' => $stored->mikrotik_device_id,
                'user_id' => Auth::guard('web')->id(),
                'operation' => self::CONFIGURE_SERVICES,
                'status' => RouterOperationStatus::Queued,
                'payload' => $payload,
            ]);

            $this->audit->record('router.services_requested', $stored, new: $payload, context: ['operation_id' => $operation->id]);

            return $operation;
        });

        ConfigureRouterServices::dispatch((int) $operation->account_id, (int) $operation->id)->afterCommit();

        return $operation->refresh();
    }

    public function changeMode(RouterConnection $connection, RouterMode $mode): RouterConnection
    {
        return DB::transaction(function () use ($connection, $mode): RouterConnection {
            $stored = $this->lockOwned($connection);
            $previous = $stored->mode;

            if ($previous === $mode) {
                return $stored;
            }

            $stored->update(['mode' => $mode]);

            if ($mode === RouterMode::ReadOnly) {
                $this->cancelQueuedOperations($stored, 'The router was switched to read-only mode.');
            }

            $this->audit->record('router.mode_changed', $stored, old: ['mode' => $previous->value], new: ['mode' => $mode->value]);

            return $stored;
        });
    }

    public function release(RouterConnection $connection): void
    {
        DB::transaction(function () use ($connection): void {
            $this->addresses->lock();
            $stored = $this->lockOwned($connection);

            if ($stored->tunnel_public_key !== null) {
                $this->peers->removePeer($stored->tunnel_public_key);
            }

            $this->cancelQueuedOperations($stored, 'The router connection was released.');

            $this->audit->record('router.connection_released', $stored, old: [
                'tunnel_ip' => $stored->tunnel_ip,
                'mode' => $stored->mode->value,
            ]);

            $stored->delete();
        });
    }

    private function lockOwned(RouterConnection $connection): RouterConnection
    {
        $stored = RouterConnection::query()
            ->where('account_id', $this->tenant->require())
            ->lockForUpdate()
            ->find($connection->getKey());

        return $stored ?? throw new NetworkException('This router connection is not available.');
    }

    private function cancelQueuedOperations(RouterConnection $connection, string $reason): void
    {
        RouterOperation::query()
            ->where('mikrotik_device_id', $connection->mikrotik_device_id)
            ->where('status', RouterOperationStatus::Queued->value)
            ->update([
                'status' => RouterOperationStatus::Failed->value,
                'error' => $reason,
                'finished_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function setupUrl(string $token): string
    {
        $base = rtrim((string) (config('network.setup.base_url') ?: config('app.url')), '/');
        $scheme = strtolower((string) parse_url($base, PHP_URL_SCHEME));

        if ($scheme !== 'https' && ! ($scheme === 'http' && config('network.setup.allow_insecure_url'))) {
            throw new NetworkException('Router setup needs an HTTPS address for this application.');
        }

        return $base.route('router-setup.download', ['token' => $token], false);
    }

    private function command(string $url): string
    {
        $file = RouterOsScript::quote('macho-setup.rsc');
        $check = str_starts_with(strtolower($url), 'https://') ? ' check-certificate='.RouterOsScript::quote(true) : '';
        $cleanup = "/file remove [find name={$file}]";

        return '{ /tool fetch url='.RouterOsScript::quote($url).$check." dst-path={$file}; "
            .":do { /import file-name={$file} } on-error={ {$cleanup}; :error \"Router setup failed.\" }; "
            ."{$cleanup} }";
    }
}
