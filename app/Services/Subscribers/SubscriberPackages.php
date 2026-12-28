<?php

namespace App\Services\Subscribers;

use App\Enums\PackageStatus;
use App\Enums\SubscriberType;
use App\Models\MikrotikDevice;
use App\Models\Package;
use Illuminate\Support\Collection;

class SubscriberPackages
{
    /** @return Collection<int, Package> */
    public function assignable(int $accountId): Collection
    {
        return Package::query()
            ->where('account_id', $accountId)
            ->whereIn('status', [PackageStatus::Live->value, PackageStatus::Hidden->value])
            ->with('routers')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    public function isAssignable(Package $package): bool
    {
        return ! $package->trashed()
            && in_array($package->status, [PackageStatus::Live, PackageStatus::Hidden], true);
    }

    /**
     * A package limited to some routers needs one of those routers.
     */
    public function isAvailableOn(Package $package, ?MikrotikDevice $router): bool
    {
        if ($router === null) {
            return ! $package->routers()->exists();
        }

        return $package->isAvailableOn($router);
    }

    /** @return list<string> */
    public function supportedTypes(Package $package): array
    {
        return collect(SubscriberType::cases())
            ->filter(fn (SubscriberType $type) => $package->supports($type))
            ->map(fn (SubscriberType $type) => $type->value)
            ->values()
            ->all();
    }
}
