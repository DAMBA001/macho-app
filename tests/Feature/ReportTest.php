<?php

namespace Tests\Feature;

use App\Models\AccessPoint;
use App\Models\Account;
use App\Models\Chain;
use App\Models\DetectedDevice;
use App\Models\FaultDetection;
use App\Models\MikrotikDevice;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_reports_index_loads_and_reports_link_appears_on_dashboard(): void
    {
        [$user] = $this->createUserAndAccount();

        $this->actingAs($user)
            ->get(route('reports.index'))
            ->assertOk()
            ->assertSee('Reports Center')
            ->assertSee('AP Inventory Report')
            ->assertSee('Scan History Report')
            ->assertSee('Fault Report')
            ->assertSee('Site Health Report')
            ->assertSee('Chain Map Report');

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Open Reports')
            ->assertSee(route('reports.index'), false);
    }

    public function test_ap_report_only_shows_own_access_points(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [, $otherAccount] = $this->createUserAndAccount('OtherCo');

        [$site, $device] = $this->createSiteAndDevice($account, 'Own Site');
        [$otherSite, $otherDevice] = $this->createSiteAndDevice($otherAccount, 'Other Site');

        $this->createAccessPoint($account, $site, $device, 'Own AP', 'AA:BB:CC:10:00:01');
        $this->createAccessPoint($otherAccount, $otherSite, $otherDevice, 'Other AP', 'AA:BB:CC:20:00:01');

        $this->actingAs($user)
            ->get(route('reports.access-points'))
            ->assertOk()
            ->assertSee('Own AP')
            ->assertSee('Own Site')
            ->assertDontSee('Other AP')
            ->assertDontSee('Other Site');
    }

    public function test_scan_report_only_shows_own_scans(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [, $otherAccount] = $this->createUserAndAccount('OtherCo');

        [$site, $device] = $this->createSiteAndDevice($account, 'Own Scan Site');
        [$otherSite, $otherDevice] = $this->createSiteAndDevice($otherAccount, 'Other Scan Site');

        $ownScan = $this->createScanResult($account, $site, $device);
        $otherScan = $this->createScanResult($otherAccount, $otherSite, $otherDevice);

        $this->actingAs($user)
            ->get(route('reports.scans'))
            ->assertOk()
            ->assertSee('#'.$ownScan->id)
            ->assertSee('Own Scan Site')
            ->assertDontSee('#'.$otherScan->id)
            ->assertDontSee('Other Scan Site');
    }

    public function test_fault_report_only_shows_own_faults(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [, $otherAccount] = $this->createUserAndAccount('OtherCo');

        [$site, $device] = $this->createSiteAndDevice($account, 'Own Fault Site');
        [$otherSite, $otherDevice] = $this->createSiteAndDevice($otherAccount, 'Other Fault Site');

        $this->createFaultDetection($account, $site, $device, 'Inspect Own AP path.');
        $this->createFaultDetection($otherAccount, $otherSite, $otherDevice, 'Inspect Other AP path.');

        $this->actingAs($user)
            ->get(route('reports.faults'))
            ->assertOk()
            ->assertSee('Own Fault Site')
            ->assertSee('Inspect Own AP path.')
            ->assertDontSee('Other Fault Site')
            ->assertDontSee('Inspect Other AP path.');
    }

    public function test_csv_exports_are_account_scoped(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [, $otherAccount] = $this->createUserAndAccount('OtherCo');

        [$site, $device] = $this->createSiteAndDevice($account, 'Own CSV Site');
        [$otherSite, $otherDevice] = $this->createSiteAndDevice($otherAccount, 'Other CSV Site');

        $this->createAccessPoint($account, $site, $device, 'Own CSV AP', 'AA:BB:CC:30:00:01');
        $this->createAccessPoint($otherAccount, $otherSite, $otherDevice, 'Other CSV AP', 'AA:BB:CC:40:00:01');

        $this->createScanResult($account, $site, $device);
        $this->createScanResult($otherAccount, $otherSite, $otherDevice);

        $this->createFaultDetection($account, $site, $device, 'Own CSV action.');
        $this->createFaultDetection($otherAccount, $otherSite, $otherDevice, 'Other CSV action.');

        $accessPointCsv = $this->streamedContent(
            $this->actingAs($user)->get(route('reports.access-points.csv'))->assertOk()
        );
        $this->assertStringContainsString('Own CSV AP', $accessPointCsv);
        $this->assertStringNotContainsString('Other CSV AP', $accessPointCsv);

        $scanCsv = $this->streamedContent(
            $this->actingAs($user)->get(route('reports.scans.csv'))->assertOk()
        );
        $this->assertStringContainsString('Own CSV Site', $scanCsv);
        $this->assertStringNotContainsString('Other CSV Site', $scanCsv);

        $faultCsv = $this->streamedContent(
            $this->actingAs($user)->get(route('reports.faults.csv'))->assertOk()
        );
        $this->assertStringContainsString('Own CSV action.', $faultCsv);
        $this->assertStringNotContainsString('Other CSV action.', $faultCsv);
    }

    private function streamedContent($response): string
    {
        ob_start();
        $response->baseResponse->sendContent();

        return (string) ob_get_clean();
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

    private function createSiteAndDevice(Account $account, string $siteName): array
    {
        $site = Site::create([
            'account_id' => $account->id,
            'name' => $siteName,
            'status' => 'active',
        ]);

        $device = MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => $siteName.' MikroTik',
            'host' => '192.168.88.1',
            'ssh_port' => 22,
            'username' => 'admin',
            'encrypted_password' => null,
            'connection_type' => 'ssh',
            'status' => 'online',
        ]);

        return [$site, $device];
    }

    private function createAccessPoint(
        Account $account,
        Site $site,
        MikrotikDevice $device,
        string $name,
        string $macAddress
    ): AccessPoint {
        return AccessPoint::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'name' => $name,
            'mac_address' => $macAddress,
            'vendor' => 'TP-Link',
            'location' => 'Pole 1',
            'status' => 'online',
            'confirmed' => true,
            'manually_added' => false,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    private function createScanResult(Account $account, Site $site, MikrotikDevice $device): ScanResult
    {
        $scan = ScanResult::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'scan_type' => 'manual_scan',
            'scan_status' => 'success',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        DetectedDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'scan_result_id' => $scan->id,
            'mac_address' => sprintf('AA:BB:CC:50:%02X:%02X', ($scan->id >> 8) & 0xFF, $scan->id & 0xFF),
            'vendor' => 'TP-Link',
            'source_bridge' => true,
            'source_dhcp' => true,
            'source_arp' => true,
            'dhcp_ip' => '192.168.88.'.$scan->id,
            'dhcp_hostname' => 'ap-'.$scan->id,
            'arp_ip' => '192.168.88.'.$scan->id,
            'confidence_score' => 85,
            'device_category' => 'likely_ap',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'ignored' => false,
        ]);

        return $scan;
    }

    private function createFaultDetection(
        Account $account,
        Site $site,
        MikrotikDevice $device,
        string $suggestedAction
    ): FaultDetection {
        $chain = Chain::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'name' => $site->name.' Chain',
            'description' => 'Report test chain',
            'sort_order' => 1,
            'status' => 'active',
        ]);

        $scan = $this->createScanResult($account, $site, $device);

        return FaultDetection::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'scan_result_id' => $scan->id,
            'chain_id' => $chain->id,
            'fault_type' => 'chain_break',
            'severity' => 'critical',
            'last_working_ap_id' => null,
            'first_missing_ap_id' => null,
            'affected_ap_ids_json' => [],
            'suggested_action' => $suggestedAction,
            'confidence_score' => 90,
            'status' => 'open',
        ]);
    }
}
