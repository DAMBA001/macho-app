<?php

namespace Tests\Feature\Foundation;

use App\Models\AccessPoint;
use App\Models\Chain;
use App\Models\ChainNode;
use App\Models\Concerns\BelongsToAccount;
use App\Models\DetectedDevice;
use App\Models\DeviceObservation;
use App\Models\Event;
use App\Models\FaultAlertDelivery;
use App\Models\FaultDetection;
use App\Models\FaultNotificationRule;
use App\Models\FreeScanAttempt;
use App\Models\GatewayHealth;
use App\Models\MikrotikDevice;
use App\Models\MikrotikPullMonitoringRun;
use App\Models\MikrotikPushSnapshot;
use App\Models\NetworkFaultEvent;
use App\Models\PushMonitoringFieldTrial;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\Subscription;
use App\Services\MikrotikPullMonitoringService;
use App\Services\MonitoringService;
use App\Tenancy\MissingTenantException;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MonitoringTenancyTest extends TestCase
{
    use CreatesMonitoringAccount, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mikrotik.scanner_mode' => 'mock']);
    }

    public function test_every_monitoring_model_is_scoped(): void
    {
        $models = [
            AccessPoint::class, Chain::class, ChainNode::class, DetectedDevice::class,
            DeviceObservation::class, Event::class, FaultAlertDelivery::class, FaultDetection::class,
            FaultNotificationRule::class, FreeScanAttempt::class, GatewayHealth::class,
            MikrotikDevice::class, MikrotikPullMonitoringRun::class, MikrotikPushSnapshot::class,
            NetworkFaultEvent::class, PushMonitoringFieldTrial::class, ScanResult::class,
            Site::class, Subscription::class,
        ];

        foreach ($models as $model) {
            $this->assertContains(BelongsToAccount::class, class_uses($model), $model);
        }
    }

    public function test_queries_fail_closed_without_an_account(): void
    {
        [$owner, , $site] = $this->monitoringAccount('A');
        $this->monitoringAccount('B');

        $this->assertSame(0, Site::query()->count());
        $this->assertSame(0, MikrotikDevice::query()->count());

        $this->actingAs($owner);
        $this->assertSame([$site->id], Site::query()->pluck('id')->all());
    }

    public function test_records_cannot_be_created_for_another_account(): void
    {
        [$owner] = $this->monitoringAccount('A');
        [, $other] = $this->monitoringAccount('B');
        $this->actingAs($owner);

        $this->expectException(MissingTenantException::class);
        Site::query()->create(['account_id' => $other->id, 'name' => 'Intruder']);
    }

    public function test_another_accounts_records_are_not_reachable(): void
    {
        [$owner, , $site] = $this->monitoringAccount('A');
        [, $other, $otherSite, $otherDevice] = $this->monitoringAccount('B');
        $otherAp = $this->accessPoint($otherDevice);
        $otherChain = Chain::query()->create([
            'account_id' => $other->id, 'site_id' => $otherSite->id,
            'mikrotik_device_id' => $otherDevice->id, 'name' => 'Hidden chain', 'status' => 'active',
        ]);
        $otherScan = ScanResult::query()->create([
            'account_id' => $other->id, 'site_id' => $otherSite->id, 'mikrotik_device_id' => $otherDevice->id,
            'scan_type' => 'manual_scan', 'scan_status' => 'success', 'started_at' => now(), 'finished_at' => now(),
        ]);
        $otherDetected = DetectedDevice::query()->create([
            'account_id' => $other->id, 'site_id' => $otherSite->id, 'mikrotik_device_id' => $otherDevice->id,
            'scan_result_id' => $otherScan->id, 'mac_address' => 'AA:BB:CC:00:00:02', 'device_category' => 'likely_ap',
        ]);
        $otherAlert = Event::query()->create([
            'account_id' => $other->id, 'site_id' => $otherSite->id, 'event_type' => 'test',
            'severity' => 'warning', 'is_alert' => true, 'title' => 'Hidden alert', 'message' => 'x',
        ]);

        $this->actingAs($owner);

        $this->get(route('sites.index'))->assertOk()->assertSee($site->name)->assertDontSee($otherSite->name);
        $this->get(route('sites.show', $otherSite))->assertNotFound();
        $this->get(route('access-points.show', $otherAp))->assertNotFound();
        $this->get(route('chains.show', $otherChain))->assertNotFound();
        $this->get(route('scan-results.show', $otherScan))->assertNotFound();
        $this->post(route('mikrotik-devices.test', [$site, $otherDevice]))->assertNotFound();
        $this->post(route('detected-devices.ignore', $otherDetected))->assertNotFound();
        $this->post(route('alerts.read', $otherAlert))->assertNotFound();
        $this->patch(route('access-points.update', $otherAp), ['name' => 'Taken', 'status' => 'online'])->assertNotFound();

        $this->assertDatabaseHas('access_points', ['id' => $otherAp->id, 'name' => 'Pole AP']);
        $this->assertDatabaseHas('events', ['id' => $otherAlert->id, 'read_at' => null]);
    }

    public function test_schedulers_process_every_account_and_restore_the_context(): void
    {
        [, $a, , $first] = $this->monitoringAccount('A');
        [, $b, , $second] = $this->monitoringAccount('B');

        foreach ([$first, $second] as $device) {
            $device->update([
                'monitoring_enabled' => true,
                'next_scheduled_scan_at' => now()->subMinute(),
                'pull_monitoring_enabled' => true,
                'pull_monitoring_interval_minutes' => 15,
                'pull_monitoring_next_run_at' => now()->subMinute(),
            ]);
        }

        $this->freezeTime();

        $this->assertSame(2, app(MonitoringService::class)->runDueScans()['scanned']);
        $this->assertSame(2, app(MikrotikPullMonitoringService::class)->runDue()['succeeded']);

        $context = app(TenantContext::class);
        $this->assertNull($context->id());
        $this->assertFalse($context->isBypassed());

        foreach ([$a, $b] as $account) {
            $this->assertSame(2, DB::table('scan_results')->where('account_id', $account->id)->count());
            $this->assertSame(1, DB::table('mikrotik_pull_monitoring_runs')->where('account_id', $account->id)->count());
        }

        $this->assertSame(0, DB::table('detected_devices')
            ->join('scan_results', 'scan_results.id', '=', 'detected_devices.scan_result_id')
            ->whereColumn('detected_devices.account_id', '!=', 'scan_results.account_id')
            ->count());
    }

    public function test_operator_commands_work_as_the_records_account(): void
    {
        [, $account, $site, $device] = $this->monitoringAccount();
        app(MonitoringService::class)->runDeviceScan($device);
        $scanId = DB::table('scan_results')->value('id');

        $commands = [
            ['macho:pull-monitor-device', ['mikrotikDevice' => $device->id, '--dry-run' => true]],
            ['macho:rescore-scan', ['scanResult' => $scanId]],
            ['macho:analyze-faults', ['scanResult' => $scanId]],
            ['macho:analyze-site-faults', ['site' => $site->id, '--device' => $device->id]],
            ['macho:ingest-observations', ['scanResult' => $scanId]],
            ['macho:simulate-routeros-push', ['mikrotikDevice' => $device->id]],
            ['macho:push-snapshot-test', ['mikrotikDevice' => $device->id]],
            ['macho:push-readiness', ['mikrotikDevice' => $device->id]],
            ['macho:field-trial-readiness', ['mikrotikDevice' => $device->id]],
            ['macho:process-fault-alerts', []],
        ];

        foreach ($commands as [$command, $arguments]) {
            $this->assertSame(0, Artisan::call($command, $arguments), $command.': '.Artisan::output());
            $this->assertNull(app(TenantContext::class)->id(), $command);
        }

        $this->assertSame(2, DB::table('mikrotik_push_snapshots')->where('account_id', $account->id)->count());
        $this->assertGreaterThan(0, DB::table('device_observations')->where('account_id', $account->id)->count());
        $this->assertSame(1, DB::table('push_monitoring_field_trials')->where('account_id', $account->id)->count());
    }

    public function test_push_snapshots_are_stored_for_the_gateways_account(): void
    {
        [, $account, , $device] = $this->monitoringAccount('A');
        [$otherOwner] = $this->monitoringAccount('B');
        $device->update(['push_enabled' => true, 'push_token_hash' => Hash::make('push-token')]);

        $this->actingAs($otherOwner)
            ->postJson(route('api.mikrotik.snapshots.store', $device), ['identity' => 'gw'], ['X-Macho-Push-Token' => 'push-token'])
            ->assertOk();

        $this->assertDatabaseHas('mikrotik_push_snapshots', ['account_id' => $account->id, 'mikrotik_device_id' => $device->id]);
        $this->assertSame($otherOwner->account_id, app(TenantContext::class)->id());

        $this->postJson('/api/v1/mikrotik/999999/snapshots', ['identity' => 'gw'])->assertNotFound();
        $this->postJson('/api/v1/mikrotik/abc/snapshots', ['identity' => 'gw'])->assertNotFound();
    }
}
