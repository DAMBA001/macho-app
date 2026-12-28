<?php

namespace App\Services\Payments;

use App\Enums\PackageStatus;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Models\Subscriber;
use App\Support\Money;
use Illuminate\Support\Collection;

/** Decides which packages can be sold with a new payment. */
class PaymentPackages
{
    /** @return Collection<int, Package> */
    public function sellable(int $accountId, string $channel = 'console'): Collection
    {
        return Package::query()
            ->where('account_id', $accountId)
            ->whereIn('status', array_map(fn (PackageStatus $s) => $s->value, $this->statuses($channel)))
            ->ordered()
            ->get();
    }

    public function problem(Package $package, string $channel, ?Subscriber $subscriber, ?MikrotikDevice $router): ?string
    {
        if ($package->trashed()) {
            return 'This package is archived and can no longer be sold.';
        }

        if (! in_array($package->status, $this->statuses($channel), true)) {
            return $package->status === PackageStatus::Off
                ? 'This package is switched off.'
                : 'This package is not available for sale here.';
        }

        if ($subscriber !== null && ! $package->supports($subscriber->type)) {
            return 'This package does not support the subscriber type.';
        }

        $routerIds = $package->routers()->pluck('mikrotik_devices.id');

        if ($routerIds->isNotEmpty() && ($router === null || ! $routerIds->contains($router->getKey()))) {
            return 'This package is not available on the subscriber\'s router.';
        }

        return null;
    }

    /** The package price after any active subscriber discount. */
    public function price(Package $package, ?Subscriber $subscriber): Money
    {
        $price = $package->price();

        if ($subscriber === null || $subscriber->discount_value === null || $subscriber->discount_value <= 0) {
            return $price;
        }

        if ($subscriber->discount_ends_at !== null && $subscriber->discount_ends_at->isPast()) {
            return $price;
        }

        $discount = match ($subscriber->discount_type) {
            'percent' => $price->percentage(min(10000, $subscriber->discount_value))->minor,
            'fixed' => $subscriber->discount_value,
            default => 0,
        };

        return new Money(max(0, $price->minor - $discount), $price->currency);
    }

    /** @return list<PackageStatus> */
    private function statuses(string $channel): array
    {
        return $channel === 'console'
            ? [PackageStatus::Live, PackageStatus::Hidden]
            : [PackageStatus::Live];
    }
}
