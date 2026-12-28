<?php

namespace Tests\Feature\Subscribers;

use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Site;
use App\Models\User;
use App\Tenancy\TenantContext;

trait CreatesSubscriberAccount
{
    private function account(string $name = 'Acme', array $attributes = []): Account
    {
        return app(TenantContext::class)->acrossAccounts(fn () => Account::query()->create($attributes + ['company_name' => $name]));
    }

    private function member(Account $account, string $role = 'owner'): User
    {
        return User::factory()->create(['account_id' => $account->id, 'role' => $role]);
    }

    private function router(Account $account, string $name = 'Main Router'): MikrotikDevice
    {
        return app(TenantContext::class)->runAs($account, function () use ($account, $name) {
            $site = Site::query()->create(['account_id' => $account->id, 'name' => $name.' Site', 'status' => 'active']);

            return MikrotikDevice::query()->create([
                'account_id' => $account->id,
                'site_id' => $site->id,
                'name' => $name,
                'host' => '8.8.4.4',
                'ssh_port' => 22,
                'username' => 'admin',
                'connection_type' => 'ssh',
                'status' => 'online',
            ]);
        });
    }

    private function useTenant(?Account $account): void
    {
        app(TenantContext::class)->set($account);
    }
}
