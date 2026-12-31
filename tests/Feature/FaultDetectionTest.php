<?php

namespace Tests\Feature;

use App\Models\AccessPoint;
use App\Models\Account;
use App\Models\Chain;
use App\Models\ChainNode;
use App\Models\DetectedDevice;
use App\Models\Event;
use App\Models\FaultDetection;
use App\Models\MikrotikDevice;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\User;
use App\Services\FaultDetectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class FaultDetectionTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_healthy_chain_creates_healthy_no_fault_result(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [$site, $device] = $this->createSiteAndDevice($account);
        $chain = $this->createChain($account, $site, $device);
        $apOne = $this->createAccessPoint($account, $site, $device, 'AP One', 'AA:BB:CC:00:40:01', 1, $chain);
        $apTwo = $this->createAccessPoint($account, $site, $device, 'AP Two', 'AA:BB:CC:00:40:02', 2, $chain);
        $scanResult = $this->createScanResult($account, $site, $device, [$apOne->mac_address, $apTwo->mac_address]);

        $faultDetection = app(FaultDetectionService::class)->detectForChain($chain, $scanResult);

        $this->assertNotNull($faultDetection);
        $this->assertEquals('healthy', $faultDetection->fault_type);
        $this->assertEquals('resolved', $faultDetection->status);
        $this->assertNull($faultDetection->first_missing_ap_id);
        $this->assertEquals([], $faultDetection->affected_ap_ids_json);
        $this->assertDatabaseCount('events', 0);
    }

    public function test_missing_middle_ap_identifies_first_missing_ap(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [$site, $device] = $this->createSiteAndDevice($account);
        $chain = $this->createChain($account, $site, $device);
        $apOne = $this->createAccessPoint($account, $site, $device, 'AP One', 'AA:BB:CC:00:50:01', 1, $chain);
        $apTwo = $this->createAccessPoint($account, $site, $device, 'AP Two', 'AA:BB:CC:00:50:02', 2, $chain);
        $apThree = $this->createAccessPoint($account, $site, $device, 'AP Three', 'AA:BB:CC:00:50:03', 3, $chain);
        $scanResult = $this->createScanResult($account, $site, $device, [$apOne->mac_address, $apThree->mac_address]);

        $faultDetection = app(FaultDetectionService::class)->detectForChain($chain, $scanResult);

        $this->assertEquals('chain_break', $faultDetection->fault_type);
        $this->assertEquals($apTwo->id, $faultDetection->first_missing_ap_id);
        $this->assertEquals($apOne->id, $faultDetection->last_working_ap_id);
        $this->assertDatabaseHas('events', [
            'account_id' => $account->id,
            'event_type' => 'chain_break',
            'related_id' => $faultDetection->id,
        ]);
    }

    public function test_downstream_aps_are_recorded_as_affected(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [$site, $device] = $this->createSiteAndDevice($account);
        $chain = $this->createChain($account, $site, $device);
        $apOne = $this->createAccessPoint($account, $site, $device, 'AP One', 'AA:BB:CC:00:60:01', 1, $chain);
        $apTwo = $this->createAccessPoint($account, $site, $device, 'AP Two', 'AA:BB:CC:00:60:02', 2, $chain);
        $apThree = $this->createAccessPoint($account, $site, $device, 'AP Three', 'AA:BB:CC:00:60:03', 3, $chain);
        $apFour = $this->createAccessPoint($account, $site, $device, 'AP Four', 'AA:BB:CC:00:60:04', 4, $chain);
        $scanResult = $this->createScanResult($account, $site, $device, [$apOne->mac_address]);

        $faultDetection = app(FaultDetectionService::class)->detectForChain($chain, $scanResult);

        $this->assertEquals($apTwo->id, $faultDetection->first_missing_ap_id);
        $this->assertEquals([$apThree->id, $apFour->id], $faultDetection->affected_ap_ids_json);
        $this->assertEquals(2, $faultDetection->affectedApCount());
    }

    public function test_user_cannot_run_fault_check_on_another_accounts_chain(): void
    {
        [$user] = $this->createUserAndAccount();
        [, $otherAccount] = $this->createUserAndAccount('OtherCo');
        [$otherSite, $otherDevice] = $this->createSiteAndDevice($otherAccount);
        $otherChain = $this->createChain($otherAccount, $otherSite, $otherDevice);

        $this->actingAs($user)
            ->post(route('chains.fault-check', $otherChain))
            ->assertNotFound();
    }

    public function test_fault_detection_runs_after_scan_if_chains_exist(): void
    {
        config(['services.mikrotik.scanner_mode' => 'mock']);

        [$user, $account] = $this->createUserAndAccount();
        [$site, $device] = $this->createSiteAndDevice($account);
        $chain = $this->createChain($account, $site, $device);
        $this->createAccessPoint($account, $site, $device, 'Mock AP One', 'C0:25:E9:10:11:01', 1, $chain);
        $this->createAccessPoint($account, $site, $device, 'Mock AP Two', 'C0:25:E9:10:11:02', 2, $chain);

        $this->actingAs($user)
            ->post(route('mikrotik-devices.free-scan', [$site, $device]))
            ->assertSessionHas('success');

        $scanResult = ScanResult::firstOrFail();

        $this->assertDatabaseHas('fault_detections', [
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'scan_result_id' => $scanResult->id,
            'chain_id' => $chain->id,
            'fault_type' => 'healthy',
            'status' => 'resolved',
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

    private function createChain(Account $account, Site $site, MikrotikDevice $device): Chain
    {
        return Chain::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'name' => 'Chain A',
            'description' => 'Test chain',
            'sort_order' => 1,
            'status' => 'active',
        ]);
    }

    private function createAccessPoint(
        Account $account,
        Site $site,
        MikrotikDevice $device,
        string $name,
        string $macAddress,
        int $position,
        Chain $chain
    ): AccessPoint {
        $accessPoint = AccessPoint::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'name' => $name,
            'mac_address' => $macAddress,
            'vendor' => 'TP-Link',
            'status' => 'online',
            'confirmed' => true,
            'manually_added' => false,
            'first_seen_at' => now()->subDay(),
            'last_seen_at' => now(),
        ]);

        ChainNode::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'chain_id' => $chain->id,
            'access_point_id' => $accessPoint->id,
            'position' => $position,
        ]);

        return $accessPoint;
    }

    private function createScanResult(Account $account, Site $site, MikrotikDevice $device, array $detectedMacs): ScanResult
    {
        $scanResult = ScanResult::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'scan_type' => 'free_scan',
            'scan_status' => 'success',
            'started_at' => now(),
            'finished_at' => now(),
            'duration_ms' => 100,
        ]);

        foreach ($detectedMacs as $index => $macAddress) {
            DetectedDevice::create([
                'account_id' => $account->id,
                'site_id' => $site->id,
                'mikrotik_device_id' => $device->id,
                'scan_result_id' => $scanResult->id,
                'mac_address' => $macAddress,
                'vendor' => 'TP-Link',
                'source_bridge' => true,
                'source_dhcp' => false,
                'source_arp' => false,
                'confidence_score' => 90 - $index,
                'device_category' => 'likely_ap',
                'first_seen_at' => now(),
                'last_seen_at' => now(),
                'ignored' => false,
            ]);
        }

        return $scanResult;
    }
}
