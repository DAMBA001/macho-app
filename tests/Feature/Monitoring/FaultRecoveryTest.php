<?php

namespace Tests\Feature\Monitoring;

use App\Models\Chain;
use App\Models\ChainNode;
use App\Models\DeviceObservation;
use App\Models\FaultDetection;
use App\Models\MikrotikPullMonitoringRun;
use App\Models\NetworkFaultEvent;
use App\Services\DeviceObservationService;
use App\Services\FaultDetectionService;
use App\Services\MikrotikPushSnapshotService;
use App\Services\NetworkFaultIntelligenceService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FaultRecoveryTest extends TestCase
{
    use BuildsNetwork, RefreshDatabase;

    private const A = 'AA:BB:CC:00:00:01';

    private const B = 'AA:BB:CC:00:00:02';

    public function test_chain_faults_close_on_recovery_and_ap_status_follows_scans(): void
    {
        [, $account] = $this->owner();
        app(TenantContext::class)->set($account);
        [$site, $device] = $this->network($account);
        $ids = ['account_id' => $account->id, 'site_id' => $site->id];
        $chain = Chain::create($ids + ['mikrotik_device_id' => $device->id, 'name' => 'Chain']);
        $a = $this->accessPoint($device, self::A, 'A');
        $b = $this->accessPoint($device, self::B, 'B');
        $replaced = $this->accessPoint($device, 'AA:BB:CC:00:00:09', 'Old');
        $replaced->update(['status' => 'replaced']);
        ChainNode::create($ids + ['chain_id' => $chain->id, 'access_point_id' => $a->id, 'position' => 1]);
        ChainNode::create($ids + ['chain_id' => $chain->id, 'access_point_id' => $b->id, 'position' => 2]);
        $faults = app(FaultDetectionService::class);

        $faults->detectForScan($this->scan($device, [self::A]));
        $this->travel(1)->minutes();
        $second = $this->scan($device, [self::A]);
        $faults->detectForScan($second);

        $this->assertSame(1, FaultDetection::where('status', 'open')->count());
        $this->assertSame($second->id, (int) FaultDetection::firstOrFail()->scan_result_id);
        $this->assertSame('online', $a->fresh()->status);
        $this->assertSame('missing', $b->fresh()->status);
        $this->assertSame('replaced', $replaced->fresh()->status);

        $this->travel(1)->minutes();
        $faults->detectForScan($this->scan($device, [self::A, self::B]));

        $this->assertSame(0, FaultDetection::where('status', 'open')->count());
        $this->assertSame('online', $b->fresh()->status);
        $this->assertTrue($b->fresh()->last_seen_at->equalTo(now()->startOfSecond()));
        $this->assertDatabaseHas('events', ['event_type' => 'fault_recovered']);
    }

    public function test_failed_scans_leave_ap_status_alone(): void
    {
        [, $account] = $this->owner();
        app(TenantContext::class)->set($account);
        [, $device] = $this->network($account);
        $a = $this->accessPoint($device, self::A);

        app(FaultDetectionService::class)->detectForScan($this->scan($device, [], 'failed'));

        $this->assertSame('unknown', $a->fresh()->status);
    }

    public function test_intelligence_events_close_when_the_network_recovers(): void
    {
        [, $account] = $this->owner();
        app(TenantContext::class)->set($account);
        [$site, $device] = $this->network($account);
        $intelligence = app(NetworkFaultIntelligenceService::class);
        $observations = app(DeviceObservationService::class);

        $intelligence->analyzePullMonitoringRun(MikrotikPullMonitoringRun::create([
            'account_id' => $account->id, 'site_id' => $site->id, 'mikrotik_device_id' => $device->id,
            'status' => 'failed', 'started_at' => now(), 'finished_at' => now(), 'error_code' => 'ssh_timeout',
        ]));
        $this->assertDatabaseHas('network_fault_events', ['fault_type' => 'pull_monitoring_failed', 'status' => 'open']);

        $this->travel(1)->minutes();
        $first = $this->scan($device, [self::A, self::B]);
        $observations->ingestScanResult($first);
        $intelligence->analyzeScanResult($first);
        $this->assertSame(0, NetworkFaultEvent::where('status', 'open')->count());

        $this->travel(1)->minutes();
        $partial = $this->scan($device, [self::A]);
        $observations->ingestScanResult($partial);
        $observations->ingestScanResult($partial->fresh());
        $intelligence->analyzeScanResult($partial);
        $this->assertSame(1, (int) DeviceObservation::where('mac_address', self::B)->value('missed_count'));
        $this->assertDatabaseHas('network_fault_events', ['fault_type' => 'missing_infrastructure_device', 'status' => 'open']);

        $this->travel(1)->minutes();
        $recovered = $this->scan($device, [self::A, self::B]);
        $observations->ingestScanResult($recovered);
        $intelligence->analyzeScanResult($recovered);
        $this->assertSame(0, NetworkFaultEvent::where('status', 'open')->count());
        $this->assertSame(0, (int) DeviceObservation::where('mac_address', self::B)->value('missed_count'));
    }

    public function test_full_push_snapshots_update_ap_status_and_heartbeats_do_not(): void
    {
        [, $account] = $this->owner();
        app(TenantContext::class)->set($account);
        [, $device] = $this->network($account);
        $a = $this->accessPoint($device, self::A);
        $b = $this->accessPoint($device, self::B);
        $push = app(MikrotikPushSnapshotService::class);

        $push->ingest($device, ['identity' => 'gw']);
        $this->assertSame('unknown', $a->fresh()->status);

        $push->ingest($device, ['bridge_hosts' => [['mac_address' => self::A, 'interface' => 'ether2']]]);
        $this->assertSame('online', $a->fresh()->status);
        $this->assertSame('missing', $b->fresh()->status);
    }
}
