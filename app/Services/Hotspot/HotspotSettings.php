<?php

namespace App\Services\Hotspot;

use App\Contracts\AuditLogger;
use App\Models\Account;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class HotspotSettings
{
    public const PREFIX_PATTERN = '/^[A-Za-z0-9._@+\-]+$/D';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    public function prefix(Account $account): string
    {
        $stored = $account->setting('hotspot.username_prefix');

        if (is_string($stored) && $this->isValidPrefix($stored)) {
            return $stored;
        }

        $default = (string) config('hotspot.username.default_prefix');

        return $this->isValidPrefix($default) ? $default : '';
    }

    public function isValidPrefix(string $prefix): bool
    {
        return $prefix === ''
            || (strlen($prefix) <= $this->maxPrefixLength() && preg_match(self::PREFIX_PATTERN, $prefix) === 1);
    }

    public function maxPrefixLength(): int
    {
        return (int) config('hotspot.username.max_prefix_length', 16);
    }

    public function updatePrefix(string $prefix): void
    {
        DB::transaction(function () use ($prefix): void {
            $account = Account::query()->lockForUpdate()->findOrFail($this->tenant->require());
            $old = $this->prefix($account);

            if ($old === $prefix && $account->setting('hotspot.username_prefix') !== null) {
                return;
            }

            $settings = $account->settings ?? [];
            $module = is_array($settings['hotspot'] ?? null) ? $settings['hotspot'] : [];
            $settings['hotspot'] = array_merge($module, ['username_prefix' => $prefix]);

            $account->settings = $settings;
            $account->save();

            $this->audit->record('hotspot.settings.updated', $account, ['username_prefix' => $old], ['username_prefix' => $prefix]);
        });
    }

    public function username(Account $account): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $length = max(6, (int) config('hotspot.username.random_length', 8));
        $suffix = '';

        for ($i = 0; $i < $length; $i++) {
            $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $this->prefix($account).$suffix;
    }
}
