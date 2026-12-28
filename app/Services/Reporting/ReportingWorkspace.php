<?php

namespace App\Services\Reporting;

use App\Models\Account;
use App\Support\Money;
use App\Tenancy\MissingTenantException;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;
use Throwable;

class ReportingWorkspace
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function account(): Account
    {
        if ($this->tenant->isBypassed()) {
            throw new MissingTenantException('Reports must run for one account.');
        }

        return $this->tenant->account();
    }

    public static function currency(Account $account): string
    {
        return strtoupper(trim((string) ($account->currency ?: config('billing.defaults.currency', 'UGX'))));
    }

    public static function timezone(Account $account): string
    {
        $timezone = (string) $account->timezone;

        if ($timezone !== '') {
            try {
                new DateTimeZone($timezone);

                return $timezone;
            } catch (Throwable) {
            }
        }

        return (string) config('billing.defaults.timezone', 'UTC');
    }

    public static function now(Account $account): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone($account));
    }

    /** A timestamp in the UTC form stored in the database. */
    public static function utc(CarbonInterface $at): string
    {
        return CarbonImmutable::instance($at)->utc()->format('Y-m-d H:i:s');
    }

    public static function money(int $minor, Account $account): Money
    {
        return new Money($minor, self::currency($account));
    }
}
