<?php

namespace App\Services\Invoicing;

use App\Enums\PackageStatus;
use App\Models\Package;
use App\Models\Subscriber;
use App\Support\Money;
use Illuminate\Support\Str;

/** Decides whether a subscriber's package can be billed on a renewal invoice. */
class RenewalPackages
{
    /** @return list<string> */
    public static function sellableStatuses(): array
    {
        return [PackageStatus::Live->value, PackageStatus::Hidden->value];
    }

    public function problem(Subscriber $subscriber, ?Package $package, string $currency): ?string
    {
        if ($package === null) {
            return 'This subscriber has no package to renew.';
        }

        if ($package->trashed()) {
            return 'This subscriber\'s package is archived and can no longer be sold.';
        }

        if (! in_array($package->status->value, self::sellableStatuses(), true)) {
            return 'This subscriber\'s package is switched off.';
        }

        if (! $package->supports($subscriber->type)) {
            return 'The package does not support the subscriber type.';
        }

        if ($package->currency !== $currency) {
            return 'The package uses another currency.';
        }

        $routers = $package->routers()->pluck('mikrotik_devices.id');

        if ($routers->isNotEmpty() && ($subscriber->mikrotik_device_id === null || ! $routers->contains($subscriber->mikrotik_device_id))) {
            return 'The package is not available on the subscriber\'s router.';
        }

        if ($this->price($package, $subscriber)->minor <= 0) {
            return 'This subscriber\'s package has no price to invoice.';
        }

        return null;
    }

    /** The package price after any active subscriber discount. */
    public function price(Package $package, Subscriber $subscriber): Money
    {
        $price = $package->price();

        if ($subscriber->discount_value === null || $subscriber->discount_value <= 0) {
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

    public function description(Package $package): string
    {
        $duration = $package->duration_value.' '.Str::plural($package->duration_unit->value, $package->duration_value);

        return Str::limit("{$package->name} renewal ({$duration})", 255, '');
    }
}
