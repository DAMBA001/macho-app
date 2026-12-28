<?php

namespace App\Services;

use App\Contracts\AuditLogger;
use App\Models\MikrotikDevice;
use App\Models\Site;
use Illuminate\Support\Facades\DB;

class NetworkAssetRemoval
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Returns a reason the site cannot be deleted, or null after deleting it. */
    public function deleteSite(Site $site): ?string
    {
        return DB::transaction(function () use ($site) {
            $deviceIds = DB::table('mikrotik_devices')->where('site_id', $site->id)->pluck('id')->all();

            $subscribers = DB::table('subscribers')
                ->where('account_id', $site->account_id)
                ->whereNull('deleted_at')
                ->where(fn ($query) => $query->where('site_id', $site->id)->orWhereIn('mikrotik_device_id', $deviceIds))
                ->exists();

            if ($subscribers) {
                return 'Move the subscribers on this site before deleting it.';
            }

            if ($this->hasRouterConnection($deviceIds)) {
                return 'Remove the managed router connections on this site before deleting it.';
            }

            $this->audit->record('site.deleted', $site, $site->only(['name', 'location', 'status']), [], [
                'gateways_deleted' => count($deviceIds),
            ]);
            $site->delete();

            return null;
        });
    }

    /** Returns a reason the gateway cannot be deleted, or null after deleting it. */
    public function deleteGateway(MikrotikDevice $device): ?string
    {
        return DB::transaction(function () use ($device) {
            $subscribers = DB::table('subscribers')
                ->where('account_id', $device->account_id)
                ->whereNull('deleted_at')
                ->where('mikrotik_device_id', $device->id)
                ->exists();

            if ($subscribers) {
                return 'Move the subscribers on this gateway before deleting it.';
            }

            if ($this->hasRouterConnection([$device->id])) {
                return 'Remove the managed router connection before deleting this gateway.';
            }

            $this->audit->record('gateway.deleted', $device, $device->only(['name', 'host', 'ssh_port', 'site_id']));
            $device->delete();

            return null;
        });
    }

    private function hasRouterConnection(array $deviceIds): bool
    {
        return $deviceIds !== [] && DB::table('router_connections')->whereIn('mikrotik_device_id', $deviceIds)->exists();
    }
}
