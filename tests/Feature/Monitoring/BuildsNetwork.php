<?php

namespace Tests\Feature\Monitoring;

use App\Models\AccessPoint;
use App\Models\Account;
use App\Models\DetectedDevice;
use App\Models\MikrotikDevice;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\User;

trait BuildsNetwork
{
    protected function owner(string $role = 'owner'): array
    {
        $account = Account::create(['company_name' => 'Test ISP', 'status' => 'trial']);
        $user = User::factory()->create(['account_id' => $account->id, 'role' => $role]);

        return [$user, $account];
    }

    protected function network(Account $account): array
    {
        $site = Site::create(['account_id' => $account->id, 'name' => 'Main Site', 'status' => 'active']);
        $device = MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => 'Main Gateway',
            'host' => 'gateway.example.com',
            'ssh_port' => 22,
            'username' => 'reader',
            'encrypted_password' => 'gateway-secret',
            'connection_type' => 'ssh',
            'status' => 'online',
        ]);

        return [$site, $device];
    }

    protected function accessPoint(MikrotikDevice $device, string $mac, string $name = 'AP'): AccessPoint
    {
        return AccessPoint::create([
            'account_id' => $device->account_id,
            'site_id' => $device->site_id,
            'mikrotik_device_id' => $device->id,
            'name' => $name,
            'mac_address' => $mac,
            'status' => 'unknown',
            'confirmed' => true,
        ]);
    }

    protected function scan(MikrotikDevice $device, array $macs = [], string $status = 'success'): ScanResult
    {
        $ids = ['account_id' => $device->account_id, 'site_id' => $device->site_id, 'mikrotik_device_id' => $device->id];
        $scan = ScanResult::create($ids + [
            'scan_type' => 'field_scan',
            'scan_status' => $status,
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        foreach ($macs as $mac) {
            DetectedDevice::create($ids + [
                'scan_result_id' => $scan->id,
                'mac_address' => $mac,
                'source_bridge' => true,
                'confidence_score' => 80,
                'device_category' => 'likely_ap',
                'last_seen_at' => now(),
            ]);
        }

        return $scan;
    }
}
