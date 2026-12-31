<?php

namespace Tests\Feature\Vouchers;

use App\Contracts\VoucherService;
use App\Data\VoucherBatchRequest;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Models\Site;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Tenancy\TenantContext;

trait CreatesVouchers
{
    protected Account $account;

    protected Package $package;

    protected function setUpVouchers(): void
    {
        config(['messaging.africastalking.api_key' => null]);
        $this->account = $this->makeAccount();
        app(TenantContext::class)->set($this->account);
        $this->package = Package::factory()->hotspot()->create(['name' => 'Day Pass']);
    }

    protected function makeAccount(string $name = 'Acme'): Account
    {
        return app(TenantContext::class)->acrossAccounts(fn () => Account::query()->create(['company_name' => $name]));
    }

    protected function member(string $role = 'owner', ?Account $account = null): User
    {
        return User::factory()->create(['account_id' => ($account ?? $this->account)->id, 'role' => $role]);
    }

    protected function as(Account $account, callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($account, $callback);
    }

    protected function service(): VoucherService
    {
        return app(VoucherService::class);
    }

    protected function batch(array $overrides = []): VoucherBatch
    {
        return $this->service()->generate(new VoucherBatchRequest(...($overrides + ['package' => $this->package, 'quantity' => 3])));
    }

    protected function voucher(?VoucherBatch $batch = null): Voucher
    {
        return ($batch ?? $this->batch(['quantity' => 1]))->vouchers()->orderBy('id')->firstOrFail();
    }

    protected function router(string $name = 'Router'): MikrotikDevice
    {
        $site = Site::query()->create(['name' => $name.' Site', 'status' => 'active']);

        return MikrotikDevice::query()->create([
            'site_id' => $site->id,
            'name' => $name,
            'host' => '8.8.4.4',
            'ssh_port' => 22,
            'username' => 'admin',
            'connection_type' => 'ssh',
            'status' => 'pending',
        ]);
    }
}
