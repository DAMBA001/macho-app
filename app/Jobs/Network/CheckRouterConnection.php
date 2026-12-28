<?php

namespace App\Jobs\Network;

use App\Models\RouterConnection;
use App\Services\Network\NetworkException;
use App\Services\Network\RouterConnectionMonitor;
use App\Services\Network\RouterStatusHistory;
use App\Services\Network\TunnelAddressAllocator;
use App\Services\Network\TunnelPeerManager;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

class CheckRouterConnection implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly int $accountId,
        public readonly int $connectionId,
    ) {
        $this->onQueue(config('billing.queues.network', 'network'));
    }

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function handle(TenantContext $tenant, RouterConnectionMonitor $monitor): void
    {
        $tenant->runAs($this->accountId, function () use ($monitor): void {
            $connection = RouterConnection::query()->where('account_id', $this->accountId)->find($this->connectionId);

            if ($connection === null || $connection->setup_token_hash !== null) {
                return;
            }

            try {
                $checked = $monitor->check($connection);
            } catch (NetworkException) {
                // Released while checking.
                return;
            }

            rescue(fn () => app(RouterStatusHistory::class)->releaseSuppressed($checked));
        });
    }

    /**
     * Restore peers lost by a tunnel server restart and queue a status check
     * for every router that has downloaded its setup.
     */
    public static function dispatchAll(TenantContext $tenant, TunnelPeerManager $peers): void
    {
        $connections = $tenant->acrossAccounts(fn () => RouterConnection::query()
            ->whereNotNull('tunnel_ip')
            ->whereNotNull('tunnel_public_key')
            ->get(['id', 'account_id', 'tunnel_ip', 'tunnel_public_key', 'setup_token_hash']));

        if ($connections->isEmpty()) {
            return;
        }

        try {
            $known = $peers->handshakes();

            foreach ($connections as $connection) {
                if (! array_key_exists($connection->tunnel_public_key, $known)) {
                    DB::transaction(function () use ($tenant, $peers, $connection): void {
                        app(TunnelAddressAllocator::class)->lock();

                        $current = $tenant->runAs((int) $connection->account_id, fn () => RouterConnection::query()
                            ->whereKey($connection->id)
                            ->where('tunnel_public_key', $connection->tunnel_public_key)
                            ->exists());

                        if ($current) {
                            $peers->addPeer($connection->tunnel_public_key, $connection->tunnel_ip);
                        }
                    });
                }
            }
        } catch (NetworkException $exception) {
            report($exception);
        }

        foreach ($connections as $connection) {
            if ($connection->setup_token_hash === null) {
                self::dispatch((int) $connection->account_id, (int) $connection->id);
            }
        }
    }
}
