<?php

namespace Tests\Feature\Network;

use App\Jobs\Network\RunManualScan;
use App\Jobs\Network\RunMonitoringScan;
use App\Jobs\Network\RunPullMonitoringScan;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Site;
use App\Models\User;
use App\Services\FreeScanService;
use App\Services\MikrotikPullMonitoringService;
use App\Services\MonitoringService;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class RouterScanJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.mikrotik.scanner_mode' => 'mock']);
    }

    public function test_manual_scan_is_queued_on_the_network_queue(): void
    {
        [$user, $site, $device] = $this->network();
        config(['queue.default' => 'database']);
        Queue::fake();

        $this->actingAs($user)
            ->post(route('mikrotik-devices.free-scan', [$site, $device]))
            ->assertRedirect(route('sites.show', $site))
            ->assertSessionHas('success', fn (string $message) => str_contains($message, 'queued'));

        Queue::assertPushedOn('network', RunManualScan::class, fn (RunManualScan $job) => $job->deviceId === $device->id
            && $job->accountId === $device->account_id);
        $this->assertDatabaseCount('scan_results', 0);
    }

    public function test_queued_manual_scan_runs_for_its_account_and_records_failures(): void
    {
        [, , $device] = $this->network();
        $seen = null;

        $scanner = Mockery::mock(FreeScanService::class);
        $scanner->shouldReceive('runFieldTrial')->once()->andReturnUsing(function (Request $request) use (&$seen): array {
            $seen = [app(TenantContext::class)->id(), $request->ip()];

            return ['success' => false, 'safe_message' => 'Cannot reach host.', 'error_code' => 'cannot_reach_host'];
        });
        $this->app->instance(FreeScanService::class, $scanner);

        (new RunManualScan($device->account_id, $device->id, '203.0.113.9', 'browser'))->handle(app(TenantContext::class));

        $this->assertSame([$device->account_id, '203.0.113.9'], $seen);
        $this->assertDatabaseHas('events', ['mikrotik_device_id' => $device->id, 'event_type' => 'ap_scan_failed']);
    }

    public function test_job_ignores_a_device_from_another_account(): void
    {
        [, , $device] = $this->network();
        $other = Account::create(['company_name' => 'Other', 'status' => 'trial']);

        $this->assertNull((new RunManualScan($other->id, $device->id))->handle(app(TenantContext::class)));
        $this->assertDatabaseCount('scan_results', 0);
    }

    public function test_scheduled_commands_queue_one_job_per_due_device(): void
    {
        [, , $device] = $this->network([
            'monitoring_enabled' => true,
            'next_scheduled_scan_at' => now()->subMinute(),
            'pull_monitoring_enabled' => true,
            'pull_monitoring_next_run_at' => now()->subMinute(),
        ]);
        config(['queue.default' => 'database']);

        $this->artisan('macho:run-monitoring-scans')->expectsOutputToContain('Monitoring scans queued: 1.')->assertExitCode(0);
        $this->artisan('macho:run-monitoring-scans')->assertExitCode(0);
        $this->artisan('macho:run-pull-monitoring')->expectsOutputToContain('Scheduled pull monitoring queued: 1.')->assertExitCode(0);

        $jobs = DB::table('jobs')->get();
        $this->assertCount(2, $jobs);
        $this->assertSame(['network'], $jobs->pluck('queue')->unique()->values()->all());
        $this->assertStringContainsString(class_basename(RunMonitoringScan::class), $jobs[0]->payload);
        $this->assertStringContainsString(class_basename(RunPullMonitoringScan::class), $jobs[1]->payload);

        $pull = Mockery::mock(MikrotikPullMonitoringService::class);
        $pull->shouldReceive('runDevice')->once()->andReturnUsing(function (MikrotikDevice $scanned) use ($device): array {
            $this->assertSame($device->id, $scanned->id);
            $this->assertSame($device->account_id, app(TenantContext::class)->id());

            return ['status' => 'succeeded', 'message' => 'Done.'];
        });
        $this->app->instance(MikrotikPullMonitoringService::class, $pull);

        // The test process can already exceed the worker's default memory limit.
        Artisan::call('queue:work', ['--queue' => 'network', '--memory' => 4096, '--stop-when-empty' => true]);

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_monitoring_job_skips_devices_that_are_no_longer_due(): void
    {
        [, , $device] = $this->network(['monitoring_enabled' => true, 'next_scheduled_scan_at' => now()->addHour()]);

        $monitoring = Mockery::mock(MonitoringService::class);
        $monitoring->shouldNotReceive('runDeviceScan');
        $this->app->instance(MonitoringService::class, $monitoring);

        $this->assertNull(RunMonitoringScan::forDevice($device)->handle(app(TenantContext::class)));
    }

    public function test_scans_of_the_same_router_do_not_overlap(): void
    {
        [, , $device] = $this->network();
        config(['queue.default' => 'database']);

        $job = new RunManualScan($device->account_id, $device->id);
        $lock = Cache::lock($job->middleware()[0]->getLockKey($job), 60);
        $this->assertTrue($lock->get());

        $job->enqueue();
        Artisan::call('queue:work', ['--queue' => 'network', '--memory' => 4096, '--once' => true]);

        $this->assertDatabaseCount('scan_results', 0);
        $this->assertSame(1, DB::table('jobs')->count());
        $lock->release();
    }

    public function test_schedules_do_not_overlap(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'macho:run-'));

        $this->assertCount(2, $events);

        foreach ($events as $event) {
            $this->assertTrue($event->withoutOverlapping);
            $this->assertTrue($event->onOneServer);
            $this->assertSame(10, $event->expiresAt);
        }
    }

    private function network(array $overrides = []): array
    {
        $account = Account::create(['company_name' => 'Job Co', 'status' => 'trial']);
        $user = User::factory()->create(['account_id' => $account->id, 'role' => 'owner', 'email_verified_at' => now()]);
        $site = Site::create(['account_id' => $account->id, 'name' => 'Job Site']);
        $device = MikrotikDevice::create(array_merge([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => 'Job Gateway',
            'host' => '8.8.4.4',
            'ssh_port' => 22,
            'username' => 'reader',
            'connection_type' => 'ssh',
            'status' => 'online',
        ], $overrides));

        return [$user, $site, $device];
    }
}
