<?php

namespace App\Services\Subscribers;

use App\Contracts\SubscriberService;
use App\Models\Account;
use App\Models\Subscriber;
use App\Support\Money;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Reads and sets the discount a subscriber gets on payments and renewal invoices. */
class SubscriberDiscount
{
    public const PERCENT = 'percent';

    public const FIXED = 'fixed';

    private const MAX_FIXED_MINOR = 1_000_000_000_000;

    public function __construct(
        private readonly SubscriberService $subscribers,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @param  string  $amount  A percentage such as 12.5, or an amount in the workspace currency.
     * @param  ?string  $endsOn  The last day (Y-m-d) the discount applies, in the workspace timezone.
     */
    public function set(Subscriber $subscriber, string $type, string $amount, ?string $endsOn = null): Subscriber
    {
        $account = $this->tenant->account();

        $value = match ($type) {
            self::PERCENT => $this->basisPoints($amount),
            self::FIXED => $this->fixed($amount, $account),
            default => throw ValidationException::withMessages(['discount_type' => 'Choose a percentage or a fixed discount.']),
        };

        return $this->subscribers->update($subscriber, [
            'discount_type' => $type,
            'discount_value' => $value,
            'discount_ends_at' => $endsOn === null || $endsOn === '' ? null : $this->endsAt($endsOn, $account),
        ]);
    }

    public function clear(Subscriber $subscriber): Subscriber
    {
        return $this->subscribers->update($subscriber, [
            'discount_type' => null,
            'discount_value' => null,
            'discount_ends_at' => null,
        ]);
    }

    public static function label(Subscriber $subscriber, string $currency): ?string
    {
        if (! $subscriber->hasDiscount()) {
            return null;
        }

        return $subscriber->discount_type === self::PERCENT
            ? self::percent($subscriber->discount_value).'% off'
            : (new Money($subscriber->discount_value, $currency))->format().' off';
    }

    public static function input(Subscriber $subscriber, string $currency): ?string
    {
        if (! $subscriber->hasDiscount()) {
            return null;
        }

        return $subscriber->discount_type === self::PERCENT
            ? self::percent($subscriber->discount_value)
            : (new Money($subscriber->discount_value, $currency))->toDecimal();
    }

    public static function percent(int $basisPoints): string
    {
        $fraction = rtrim(str_pad((string) ($basisPoints % 100), 2, '0', STR_PAD_LEFT), '0');

        return intdiv($basisPoints, 100).($fraction === '' ? '' : '.'.$fraction);
    }

    private function basisPoints(string $amount): int
    {
        if (! preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', trim($amount), $parts)) {
            throw ValidationException::withMessages(['discount_amount' => 'Enter a percentage with up to two decimal places, such as 10 or 12.5.']);
        }

        $bps = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');

        if ($bps < 1 || $bps > 10000) {
            throw ValidationException::withMessages(['discount_amount' => 'Enter a percentage above 0 and up to 100.']);
        }

        return $bps;
    }

    private function fixed(string $amount, Account $account): int
    {
        $currency = (string) $account->currency;

        try {
            $money = Money::fromDecimal($amount, $currency);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['discount_amount' => str_starts_with($e->getMessage(), 'Invalid amount')
                ? 'Enter the discount as a number.'
                : $e->getMessage()]);
        }

        if ($money->minor < 1 || $money->minor > self::MAX_FIXED_MINOR) {
            throw ValidationException::withMessages(['discount_amount' => $money->minor < 1 ? 'Enter a discount above zero.' : 'This discount is too large.']);
        }

        return $money->minor;
    }

    private function endsAt(string $day, Account $account): CarbonImmutable
    {
        $timezone = $account->timezone ?: config('billing.defaults.timezone');
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $day, $timezone)->endOfDay()->startOfSecond();

        if ($end->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages(['discount_ends_on' => 'Choose today or a later date.']);
        }

        return $end->utc();
    }
}
