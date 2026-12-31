<?php

namespace App\Services\Portal;

use App\Contracts\AuditLogger;
use App\Models\Account;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class PortalSettings
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    public function enabled(Account $account): bool
    {
        $stored = $account->setting('portal.enabled');

        return is_bool($stored) ? $stored : (bool) config('portal.enabled_by_default', true);
    }

    public function setEnabled(bool $enabled): void
    {
        DB::transaction(function () use ($enabled): void {
            $account = Account::query()->lockForUpdate()->findOrFail($this->tenant->require());
            $old = $this->enabled($account);

            if ($old === $enabled && $account->setting('portal.enabled') !== null) {
                return;
            }

            $settings = $account->settings ?? [];
            $module = is_array($settings['portal'] ?? null) ? $settings['portal'] : [];
            $settings['portal'] = array_merge($module, ['enabled' => $enabled]);

            $account->settings = $settings;
            $account->save();

            $this->audit->record('portal.settings.updated', $account, ['enabled' => $old], ['enabled' => $enabled]);
        });
    }

    /** The address subscribers use to reach this workspace's portal. */
    public function url(Account $account): ?string
    {
        if (blank($account->slug)) {
            return null;
        }

        $configured = trim((string) config('portal.url'));
        $base = rtrim($configured !== '' ? $configured : (string) config('app.url'), '/');

        return $base.route('portal.home', ['slug' => $account->slug], false);
    }
}
