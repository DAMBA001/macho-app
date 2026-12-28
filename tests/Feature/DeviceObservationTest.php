<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\DetectedDevice;
use App\Models\DeviceObservation;
use App\Models\MikrotikDevice;
use App\Models\ScanResult;
use App\Models\Site;
use App\Services\DeviceObservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class DeviceObservationTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_observation_is_created_from_scan_result_devices(): void
    {
        [$account, $site, $gateway] = $this->network();
        $scan = $this->scan($account, $site, $gateway, now());
        $this->detectedDevice($scan, [
            'mac_address' => '58:B4:BB:F1:70:9C',
            'vendor' => 'Tenda',
            'dhcp_ip' => '10.10.255.254',
            'dhcp_hostname' => 'EW1200-F1709C',
            'confidence_score' => 95,
            'device_category' => 'likely_ap',
            'detection_reasons' => ['Seen in bridge host table', 'Static-IP-like management address'],
            'detection_warnings' => ['Needs field verification before confirming as an AP.'],
        ]);

        app(DeviceObservationService::class)->ingestScanResult($scan);

        $observation = DeviceObservation::firstOrFail();

        $this->assertSame('58:B4:BB:F1:70:9C', $observation->mac_address);
        $this->assertSame('10.10.255.254', $observation->ip_address);
        $this->assertSame('EW1200-F1709C', $observation->hostname);
        $this->assertSame('Tenda', $observation->vendor);
        $this->assertSame('ether3', $observation->bridge_interface);
        $this->assertSame('likely_ap', $observation->device_category);
        $this->assertSame(95, $observation->confidence_score);
        $this->assertSame('High', $observation->confidence_band);
        $this->assertSame(1, $observation->seen_count);
        $this->assertSame('scan_result', $observation->source);
        $this->assertContains('Static-IP-like management address', $observation->reasons_json['reasons']);
        $this->assertTrue($observation->evidence_json['source_bridge']);
    }

    public function test_same_mac_on_same_gateway_updates_existing_observation_and_preserves_first_seen(): void
    {
        [$account, $site, $gateway] = $this->network();
        $firstSeen = now()->subDay()->startOfSecond();
        $lastSeen = now()->startOfSecond();

        $firstScan = $this->scan($account, $site, $gateway, $firstSeen);
        $this->detectedDevice($firstScan, [
            'mac_address' => 'AA-BB-CC-11-22-33',
            'dhcp_ip' => '10.10.0.10',
            'dhcp_hostname' => 'old-ap-name',
            'vendor' => 'Unknown',
            'confidence_score' => 50,
            'device_category' => 'possible_ap',
        ]);

        $secondScan = $this->scan($account, $site, $gateway, $lastSeen);
        $this->detectedDevice($secondScan, [
            'mac_address' => 'AA:BB:CC:11:22:33',
            'dhcp_ip' => '10.10.0.11',
            'dhcp_hostname' => 'new-ap-name',
            'vendor' => 'TP-Link',
            'confidence_score' => 75,
            'device_category' => 'likely_ap',
        ]);

        $service = app(DeviceObservationService::class);
        $service->ingestScanResult($firstScan);
        $service->ingestScanResult($secondScan);
        $service->ingestScanResult($secondScan);

        $this->assertDatabaseCount('device_observations', 1);

        $observation = DeviceObservation::firstOrFail();
        $this->assertSame(2, $observation->seen_count);
        $this->assertTrue($observation->first_seen_at->equalTo($firstSeen));
        $this->assertTrue($observation->last_seen_at->equalTo($lastSeen));
        $this->assertSame('10.10.0.11', $observation->ip_address);
        $this->assertSame('new-ap-name', $observation->hostname);
        $this->assertSame('TP-Link', $observation->vendor);
        $this->assertSame('likely_ap', $observation->device_category);
        $this->assertSame('High', $observation->confidence_band);
    }

    public function test_different_gateway_site_or_account_does_not_merge_observations(): void
    {
        [$account, $site, $gateway] = $this->network('FirstCo');
        [$otherAccount, $otherSite, $otherGateway] = $this->network('SecondCo');

        $firstScan = $this->scan($account, $site, $gateway, now());
        $this->detectedDevice($firstScan, ['mac_address' => 'AA:BB:CC:11:22:33']);

        $otherScan = $this->scan($otherAccount, $otherSite, $otherGateway, now());
        $this->detectedDevice($otherScan, ['mac_address' => 'AA:BB:CC:11:22:33']);

        app(DeviceObservationService::class)->ingestScanResult($firstScan);
        app(DeviceObservationService::class)->ingestScanResult($otherScan);

        $this->assertDatabaseCount('device_observations', 2);
    }

    public function test_artisan_command_ingests_existing_scan_result(): void
    {
        [$account, $site, $gateway] = $this->network();
        $scan = $this->scan($account, $site, $gateway, now());
        $this->detectedDevice($scan, ['mac_address' => 'AA:BB:CC:11:22:33']);

        $this->artisan('macho:ingest-observations', ['scanResult' => $scan->id])
            ->expectsOutput('Device observations ingested.')
            ->expectsOutput('scan_result_id: ' . $scan->id)
            ->expectsOutput('observations_touched: 1')
            ->assertExitCode(0);

        $this->assertDatabaseCount('device_observations', 1);
    }

    private function network(string $company = 'TestCo'): array
    {
        $account = Account::create([
            'company_name' => $company,
            'status' => 'trial',
        ]);
        $site = Site::create([
            'account_id' => $account->id,
            'name' => $company . ' Site',
        ]);
        $gateway = MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => $company . ' Gateway',
            'host' => '10.10.0.1',
            'ssh_port' => 22,
            'username' => 'macho_read',
            'connection_type' => 'ssh',
            'status' => 'online',
        ]);

        return [$account, $site, $gateway];
    }

    private function scan(Account $account, Site $site, MikrotikDevice $gateway, $finishedAt): ScanResult
    {
        return ScanResult::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $gateway->id,
            'scan_type' => 'field_scan',
            'scan_status' => 'success',
            'started_at' => $finishedAt->copy()->subMinute(),
            'finished_at' => $finishedAt,
            'duration_ms' => 1000,
            'raw_summary_json' => [
                'detected_devices' => [[
                    'mac_address' => 'AA:BB:CC:11:22:33',
                    'bridge_interface' => 'ether3',
                ]],
            ],
        ]);
    }

    private function detectedDevice(ScanResult $scan, array $overrides = []): DetectedDevice
    {
        $mac = $overrides['mac_address'] ?? 'AA:BB:CC:11:22:33';
        $raw = $scan->raw_summary_json;
        $raw['detected_devices'] = [[
            'mac_address' => $mac,
            'bridge_interface' => $overrides['bridge_interface'] ?? 'ether3',
        ]];
        $scan->update(['raw_summary_json' => $raw]);

        return DetectedDevice::create(array_merge([
            'account_id' => $scan->account_id,
            'site_id' => $scan->site_id,
            'mikrotik_device_id' => $scan->mikrotik_device_id,
            'scan_result_id' => $scan->id,
            'mac_address' => $mac,
            'vendor' => 'Unknown',
            'source_bridge' => true,
            'source_dhcp' => true,
            'source_arp' => true,
            'dhcp_ip' => '10.10.0.10',
            'dhcp_hostname' => 'device',
            'arp_ip' => '10.10.0.10',
            'confidence_score' => 50,
            'device_category' => 'possible_ap',
            'detection_reasons' => ['Seen in bridge host table'],
            'detection_warnings' => ['Needs field verification before confirming as an AP.'],
            'first_seen_at' => $scan->finished_at,
            'last_seen_at' => $scan->finished_at,
            'ignored' => false,
        ], $overrides));
    }
}
