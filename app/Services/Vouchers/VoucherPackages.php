<?php

namespace App\Services\Vouchers;

use App\Enums\PackageStatus;
use App\Models\Package;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Decides which packages vouchers can be issued for and redeemed against. */
class VoucherPackages
{
    /** @return Collection<int, Package> */
    public function issuable(int $accountId): Collection
    {
        return Package::query()
            ->where('account_id', $accountId)
            ->whereIn('status', [PackageStatus::Live->value, PackageStatus::Hidden->value])
            ->ordered()
            ->get();
    }

    /** Staff may issue vouchers for hidden packages, so those stay redeemable. */
    public function problem(Package $package): ?string
    {
        return match (true) {
            $package->trashed() => 'This package is archived.',
            $package->status === PackageStatus::Off => 'This package is switched off.',
            default => null,
        };
    }

    public static function duration(Package $package): string
    {
        return $package->duration_value.' '.Str::plural($package->duration_unit->value, $package->duration_value);
    }

    public static function speed(?int $kbps): ?string
    {
        if ($kbps === null || $kbps <= 0) {
            return null;
        }

        return $kbps >= 1000 ? self::number($kbps / 1000).' Mbps' : $kbps.' kbps';
    }

    public static function data(?int $bytes): string
    {
        if ($bytes === null) {
            return 'Unlimited data';
        }

        return match (true) {
            $bytes >= 1_000_000_000 => self::number($bytes / 1_000_000_000).' GB',
            $bytes >= 1_000_000 => self::number($bytes / 1_000_000).' MB',
            default => self::number($bytes / 1000).' KB',
        };
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ','), '0'), '.');
    }
}
