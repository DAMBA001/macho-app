<?php

namespace App\Services\Network;

use App\Models\RouterConnection;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Hands out tunnel addresses that are unique across every account.
 */
class TunnelAddressAllocator
{
    public function network(): Ipv4Network
    {
        $network = Ipv4Network::parse((string) config('network.tunnel.range'));

        if ($network->prefix < 8 || $network->prefix > 29 || ! $network->isPrivate()) {
            throw new NetworkException('The tunnel range must be a private IPv4 network between /8 and /29.');
        }

        return $network;
    }

    public function serverAddress(): string
    {
        return $this->network()->host(1);
    }

    public function isRouterAddress(?string $address): bool
    {
        if ($address === null) {
            return false;
        }

        $network = $this->network();

        if (! $network->contains($address)) {
            return false;
        }

        $value = ip2long($address);

        return $value > $network->base + 1 && $value < $network->last()
            && $address !== config('network.radius.address');
    }

    /**
     * Serialize allocation for the rest of the current transaction.
     */
    public function lock(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(?)', [7_402_501]);
        }
    }

    public function next(): string
    {
        $network = $this->network();

        $used = app(TenantContext::class)->acrossAccounts(fn () => RouterConnection::query()
            ->whereNotNull('tunnel_ip')
            ->pluck('tunnel_ip')
            ->flip());

        for ($offset = 2; $offset < $network->size() - 1; $offset++) {
            $candidate = $network->host($offset);

            if (! $used->has($candidate) && $candidate !== config('network.radius.address')) {
                return $candidate;
            }
        }

        throw new NetworkException('No tunnel addresses are left. Ask the platform operator to widen the tunnel range.');
    }
}
