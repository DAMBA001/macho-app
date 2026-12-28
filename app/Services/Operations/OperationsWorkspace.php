<?php

namespace App\Services\Operations;

use App\Models\Account;
use App\Support\Money;
use App\Tenancy\MissingTenantException;
use App\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Shared helpers for the expenses and equipment screens. */
class OperationsWorkspace
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function account(): Account
    {
        if ($this->tenant->isBypassed()) {
            throw new MissingTenantException('Operations must run for one account.');
        }

        return $this->tenant->account();
    }

    public function currency(Account $account): string
    {
        return strtoupper($account->currency ?: config('billing.defaults.currency'));
    }

    public function timezone(Account $account): string
    {
        return $account->timezone ?: config('billing.defaults.timezone');
    }

    public function today(Account $account): string
    {
        return now($this->timezone($account))->toDateString();
    }

    /** Start of a workspace calendar day, in UTC. */
    public function startOfDay(string $date, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, $timezone)->startOfDay()->utc();
    }

    public function money(?string $value, string $currency, string $field, bool $positive = false): Money
    {
        $value = str_replace([',', ' '], '', trim((string) $value));

        try {
            $money = Money::fromDecimal($value === '' ? '0' : $value, $currency);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }

        if ($money->minor < 0 || ($positive && $money->minor === 0)) {
            throw ValidationException::withMessages([$field => $positive ? 'Enter an amount greater than zero.' : 'Enter zero or a positive amount.']);
        }

        if ($money->minor > (int) config('operations.max_amount_minor')) {
            throw ValidationException::withMessages([$field => 'This amount is too large.']);
        }

        return $money;
    }

    public static function label(string $group, ?string $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        $labels = (array) config("operations.{$group}", []);

        return (string) ($labels[$value] ?? Str::ucfirst(str_replace('_', ' ', $value)));
    }

    public static function search(string $term): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower(trim($term))).'%';
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public static function snapshot(Model $model, array $fields): array
    {
        $values = [];

        foreach ($fields as $field) {
            $value = $model->getAttribute($field);
            $values[$field] = match (true) {
                $value instanceof BackedEnum => $value->value,
                $value instanceof CarbonInterface => $value->toIso8601String(),
                default => $value,
            };
        }

        return $values;
    }
}
