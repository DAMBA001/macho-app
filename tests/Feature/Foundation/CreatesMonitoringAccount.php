<?php

namespace Tests\Feature\Foundation;

use App\Models\AccessPoint;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Plan;
use App\Models\Site;
use App\Models\Subscription;
use App\Models\User;

trait CreatesMonitoringAccount
{
    /** @return array{User, Account, Site, MikrotikDevice} */
    private function monitoringAccount(string $name = 'Acme'): array
    {
        $account = Account::query()->create(['company_name' => $name, 'status' => 'trial']);
        $owner = $this->member($account, 'owner');

        $plan = Plan::query()->firstOrCreate(['slug' => 'test_plan'], [
            'name' => 'Test',
            'monthly_price' => 100000,
            'currency' => 'UGX',
            'max_sites' => 10,
            'max_mikrotiks' => 10,
            'max_aps' => 100,
            'supports_continuous_monitoring' => true,
            'supports_alerts' => true,
            'supports_reports' => true,
            'is_active' => true,
        ]);

        Subscription::query()->create([
            'account_id' => $account->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now(),
            'renews_at' => now()->addMonth(),
        ]);

        $site = Site::query()->create(['account_id' => $account->id, 'name' => $name.' Site', 'status' => 'active']);

        $device = MikrotikDevice::query()->create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => $name.' Gateway',
            'host' => '192.168.88.1',
            'ssh_port' => 22,
            'username' => 'admin',
            'connection_type' => 'ssh',
            'status' => 'online',
        ]);

        return [$owner, $account, $site, $device];
    }

    private function member(Account $account, string $role): User
    {
        return User::factory()->create(['account_id' => $account->id, 'role' => $role]);
    }

    private function accessPoint(MikrotikDevice $device, string $mac = 'AA:BB:CC:00:00:01'): AccessPoint
    {
        return AccessPoint::query()->create([
            'account_id' => $device->account_id,
            'site_id' => $device->site_id,
            'mikrotik_device_id' => $device->id,
            'name' => 'Pole AP',
            'mac_address' => $mac,
            'status' => 'online',
            'confirmed' => true,
        ]);
    }
}
