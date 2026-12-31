<?php

namespace App\Services\Invoicing;

use App\Contracts\AuditLogger;
use App\Models\Account;
use App\Tenancy\MissingTenantException;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Per-workspace invoicing options, stored under accounts.settings.invoicing. */
class InvoicingSettings
{
    public const KEY = 'invoicing';

    public const PREFIX_PATTERN = '/^[A-Za-z0-9\/_-]{1,12}$/D';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    public function account(): Account
    {
        if ($this->tenant->isBypassed()) {
            throw new MissingTenantException('Invoicing must run for one account.');
        }

        return $this->tenant->account();
    }

    /** @return array{prefix: string, tax_rate_bps: int, due_days: int, recurring_enabled: bool, recurring_lead_days: int} */
    public function for(Account $account): array
    {
        $read = fn (string $key) => $account->setting(self::KEY.'.'.$key, config('invoicing.defaults.'.$key));

        $prefix = (string) $read('prefix');

        return [
            'prefix' => preg_match(self::PREFIX_PATTERN, $prefix) ? $prefix : 'INV-',
            'tax_rate_bps' => $this->clamp($read('tax_rate_bps'), 0, 10000),
            'due_days' => $this->clamp($read('due_days'), 0, (int) config('invoicing.max_due_days')),
            'recurring_enabled' => filter_var($read('recurring_enabled'), FILTER_VALIDATE_BOOLEAN),
            'recurring_lead_days' => $this->clamp($read('recurring_lead_days'), 1, (int) config('invoicing.max_lead_days')),
        ];
    }

    /** @param  array<string, mixed>  $values */
    public function save(array $values): array
    {
        $id = $this->account()->id;

        return DB::transaction(function () use ($id, $values) {
            $account = Account::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $old = $this->for($account);

            $settings = $account->settings ?? [];
            $current = is_array($settings[self::KEY] ?? null) ? $settings[self::KEY] : [];
            $settings[self::KEY] = array_merge($current, array_intersect_key($values, $old));
            $account->settings = $settings;
            $account->save();

            $new = $this->for($account);

            if ($new !== $old) {
                $this->audit->record('invoicing_settings.updated', null, $old, $new);
            }

            return $new;
        });
    }

    public function currency(Account $account): string
    {
        return strtoupper($account->currency ?: config('billing.defaults.currency'));
    }

    public function timezone(Account $account): string
    {
        return $account->timezone ?: config('billing.defaults.timezone');
    }

    /** Format basis points as a percentage, such as 18 or 12.5. */
    public static function percent(int $basisPoints): string
    {
        $whole = intdiv($basisPoints, 100);
        $fraction = rtrim(str_pad((string) ($basisPoints % 100), 2, '0', STR_PAD_LEFT), '0');

        return $fraction === '' ? (string) $whole : "{$whole}.{$fraction}";
    }

    private function clamp(mixed $value, int $min, int $max): int
    {
        return max($min, min($max, is_numeric($value) ? (int) $value : $min));
    }
}
