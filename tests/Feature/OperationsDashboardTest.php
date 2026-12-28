<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\DetectedDevice;
use App\Models\Event;
use App\Models\MikrotikDevice;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class OperationsDashboardTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.mikrotik.scanner_mode' => 'mock']);
    }

    public function test_user_sees_only_own_scans_in_scan_history(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [$site, $device] = $this->createSiteAndDevice($account);
        $ownScan = $this->createScanResult($account, $site, $device);

        [, $otherAccount] = $this->createUserAndAccount('OtherCo');
        [$otherSite, $otherDevice] = $this->createSiteAndDevice($otherAccount);
        $otherScan = $this->createScanResult($otherAccount, $otherSite, $otherDevice);

        $this->actingAs($user)
            ->get(route('scans.index'))
            ->assertOk()
            ->assertSee('#' . $ownScan->id)
            ->assertDontSee('#' . $otherScan->id)
            ->assertSee(route('scan-results.show', $ownScan), false);
    }

    public function test_user_sees_only_own_activity_events(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [$site, $device] = $this->createSiteAndDevice($account);

        [, $otherAccount] = $this->createUserAndAccount('OtherCo');
        [$otherSite, $otherDevice] = $this->createSiteAndDevice($otherAccount);

        Event::log($account->id, $site->id, 'ap_scan_completed', 'info', 'Own Event', 'Own message', $device->id);
        Event::log($otherAccount->id, $otherSite->id, 'ap_scan_completed', 'info', 'Other Event', 'Other message', $otherDevice->id);

        $this->actingAs($user)
            ->get(route('activity.index'))
            ->assertOk()
            ->assertSee('Own Event')
            ->assertDontSee('Other Event');
    }

    public function test_dashboard_loads_with_operations_summary(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [$site, $device] = $this->createSiteAndDevice($account);
        $this->createScanResult($account, $site, $device);
        Event::log($account->id, $site->id, 'ap_scan_completed', 'info', 'Scan completed', 'Scan message', $device->id);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Sites')
            ->assertSee('MikroTiks')
            ->assertSee('Confirmed APs')
            ->assertSee('Chains')
            ->assertSee('Recent Scans')
            ->assertSee('Open Faults')
            ->assertSee('Latest Scan')
            ->assertSee('Recent Activity')
            ->assertSee('View Scan History');
    }

    public function test_key_actions_create_events(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [$site, $device] = $this->createSiteAndDevice($account);

        $this->actingAs($user)
            ->post(route('mikrotik-devices.test', [$site, $device]))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('events', [
            'account_id' => $account->id,
            'event_type' => 'mikrotik_test_success',
        ]);

        $this->actingAs($user)
            ->post(route('mikrotik-devices.free-scan', [$site, $device]))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('events', [
            'account_id' => $account->id,
            'event_type' => 'ap_scan_completed',
        ]);

        $detectedDevice = DetectedDevice::where('account_id', $account->id)->firstOrFail();

        $this->actingAs($user)
            ->post(route('detected-devices.confirm-ap', $detectedDevice))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('events', [
            'account_id' => $account->id,
            'event_type' => 'ap_confirmed',
        ]);

        $ignoredDevice = DetectedDevice::where('account_id', $account->id)
            ->where('id', '!=', $detectedDevice->id)
            ->firstOrFail();

        $this->actingAs($user)
            ->post(route('detected-devices.ignore', $ignoredDevice))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('events', [
            'account_id' => $account->id,
            'event_type' => 'detected_device_ignored',
        ]);

        $this->actingAs($user)
            ->post(route('mikrotik-devices.free-scan', [$site, $device]))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('events', [
            'account_id' => $account->id,
            'event_type' => 'ap_scan_completed',
        ]);
    }

    private function createUserAndAccount(string $companyName = 'TestCo'): array
    {
        $account = Account::create([
            'company_name' => $companyName,
            'status' => 'trial',
        ]);

        $user = User::factory()->create([
            'account_id' => $account->id,
            'email_verified_at' => now(),
        ]);

        return [$user, $account];
    }

    private function createSiteAndDevice(Account $account): array
    {
        $site = Site::create([
            'account_id' => $account->id,
            'name' => $account->company_name . ' Site',
            'status' => 'active',
        ]);

        $device = MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => 'Main MikroTik',
            'host' => '192.168.88.1',
            'ssh_port' => 22,
            'username' => 'admin',
            'encrypted_password' => null,
            'connection_type' => 'ssh',
            'status' => 'online',
        ]);

        return [$site, $device];
    }

    private function createScanResult(Account $account, Site $site, MikrotikDevice $device): ScanResult
    {
        return ScanResult::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'scan_type' => 'free_scan',
            'scan_status' => 'success',
            'started_at' => now(),
            'finished_at' => now(),
            'duration_ms' => 100,
        ]);
    }
}
