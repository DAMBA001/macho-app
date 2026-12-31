<?php

namespace App\Services;

use App\Models\MikrotikDevice;
use App\Models\Site;
use Illuminate\Support\Facades\DB;

class NetworkAssetRemoval
{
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

            if ($this->limitsPackage($deviceIds)) {
                return 'Change the router limits of packages that are only available on this site before deleting it.';
            }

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

            if ($this->limitsPackage([$device->id])) {
                return 'Change the router limits of packages that are only available on this gateway before deleting it.';
            }

            $device->delete();

            return null;
        });
    }

    /** Whether deleting these routers would lift a package's router limit. */
    public function limitsPackage(array $deviceIds): bool
    {
        if ($deviceIds === []) {
            return false;
        }

        $packageIds = DB::table('package_routers')
            ->join('packages', 'packages.id', '=', 'package_routers.package_id')
            ->whereNull('packages.deleted_at')
            ->whereIn('package_routers.mikrotik_device_id', $deviceIds)
            ->pluck('package_routers.package_id')
            ->unique();

        if ($packageIds->isEmpty()) {
            return false;
        }

        $remaining = DB::table('package_routers')
            ->whereIn('package_id', $packageIds)
            ->whereNotIn('mikrotik_device_id', $deviceIds)
            ->pluck('package_id');

        return $packageIds->diff($remaining)->isNotEmpty();
    }

    private function hasRouterConnection(array $deviceIds): bool
    {
        return $deviceIds !== [] && DB::table('router_connections')->whereIn('mikrotik_device_id', $deviceIds)->exists();
    }
}
