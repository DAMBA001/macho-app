<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\DeviceObservation;
use App\Models\MikrotikDevice;
use App\Models\MikrotikPullMonitoringRun;
use App\Models\Site;
use App\Models\User;
use App\Services\MikrotikPullMonitoringService;
use App\Services\MikrotikScanParserService;
use App\Services\MikrotikScannerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class PullMonitoringTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.mikrotik.scanner_mode' => 'mock']);
    }

    public function test_owner_can_enable_disable_and_update_pull_monitoring_interval(): void
    {
        [$user, $site, $device] = $this->network();

        $this->actingAs($user)
            ->patch(route('mikrotik-devices.pull-monitoring.update', [$site, $device]), [
                'pull_action' => 'enable',
                'pull_monitoring_interval_minutes' => 30,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $device->refresh();
        $this->assertTrue($device->pull_monitoring_enabled);
        $this->assertSame(30, $device->pull_monitoring_interval_minutes);
        $this->assertNotNull($device->pull_monitoring_next_run_at);

        $this->actingAs($user)
            ->patch(route('mikrotik-devices.pull-monitoring.update', [$site, $device]), [
                'pull_action' => 'update_interval',
                'pull_monitoring_interval_minutes' => 360,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $device->refresh();
        $this->assertSame(360, $device->pull_monitoring_interval_minutes);
        $this->assertTrue($device->pull_monitoring_next_run_at->greaterThan(now()->addMinutes(350)));

        $this->actingAs($user)
            ->patch(route('mikrotik-devices.pull-monitoring.update', [$site, $device]), [
                'pull_action' => 'disable',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $device->refresh();
        $this->assertFalse($device->pull_monitoring_enabled);
        $this->assertNull($device->pull_monitoring_next_run_at);
    }

    public function test_due_selection_excludes_disabled_and_not_due_devices(): void
    {
        [, $site, $dueDevice] = $this->network();
        $disabled = $this->device($site, [
            'name' => 'Disabled Pull',
            'pull_monitoring_enabled' => false,
            'pull_monitoring_next_run_at' => now()->subMinute(),
        ]);
        $future = $this->device($site, [
            'name' => 'Future Pull',
            'pull_monitoring_enabled' => true,
            'pull_monitoring_next_run_at' => now()->addHour(),
        ]);
        $dueDevice->update([
            'pull_monitoring_enabled' => true,
            'pull_monitoring_next_run_at' => now()->subMinute(),
        ]);

        $ids = app(MikrotikPullMonitoringService::class)->dueDevices()->pluck('id')->all();

        $this->assertContains($dueDevice->id, $ids);
        $this->assertNotContains($disabled->id, $ids);
        $this->assertNotContains($future->id, $ids);
    }

    public function test_dry_run_command_does_not_scan_or_create_run_records(): void
    {
        [, , $device] = $this->network();
        $device->update([
            'pull_monitoring_enabled' => true,
            'pull_monitoring_next_run_at' => now()->subMinute(),
        ]);

        $this->artisan('macho:run-pull-monitoring', ['--dry-run' => true])
            ->expectsOutputToContain('due for scheduled pull monitoring')
            ->expectsOutputToContain('dry-run: 1')
            ->assertExitCode(0);

        $this->assertDatabaseCount('scan_results', 0);
        $this->assertDatabaseCount('mikrotik_pull_monitoring_runs', 0);
    }

    public function test_successful_pull_creates_run_record_scan_result_and_observations(): void
    {
        [, , $device] = $this->network();
        $device->update([
            'pull_monitoring_enabled' => true,
            'pull_monitoring_interval_minutes' => 15,
            'pull_monitoring_next_run_at' => now()->subMinute(),
        ]);

        $this->artisan('macho:run-pull-monitoring')->assertExitCode(0);

        $this->assertDatabaseHas('mikrotik_pull_monitoring_runs', [
            'mikrotik_device_id' => $device->id,
            'status' => 'succeeded',
            'detected_device_count' => 8,
            'ap_candidate_count' => 5,
            'gateway_health_status' => 'online',
        ]);
        $this->assertDatabaseHas('scan_results', [
            'mikrotik_device_id' => $device->id,
            'scan_type' => 'scheduled_pull',
            'scan_status' => 'success',
        ]);
        $this->assertDatabaseCount('device_observations', 8);

        $device->refresh();
        $this->assertSame('succeeded', $device->pull_monitoring_last_status);
        $this->assertSame(0, $device->pull_monitoring_consecutive_failures);
        $this->assertNotNull($device->pull_monitoring_last_run_at);
        $this->assertTrue($device->pull_monitoring_next_run_at->greaterThan(now()->addMinutes(10)));
    }

    public function test_failed_pull_creates_failed_run_and_does_not_expose_secret(): void
    {
        config(['services.mikrotik.scanner_mode' => 'real']);
        app()->bind(MikrotikScannerService::class, function () {
            return new class(app(MikrotikScanParserService::class)) extends MikrotikScannerService {
                public function scanForAps(MikrotikDevice $device): array
                {
                    return [
                        'success' => false,
                        'error_code' => 'cannot_reach_host',
                        'stage' => 'tcp_check',
                        'safe_message' => 'Cannot reach host.',
                        'message' => 'Cannot reach host with password=super-secret-value.',
                    ];
                }
            };
        });

        [, , $device] = $this->network();
        $device->update([
            'encrypted_password' => 'super-secret-value',
            'pull_monitoring_enabled' => true,
            'pull_monitoring_next_run_at' => now()->subMinute(),
        ]);

        $this->artisan('macho:run-pull-monitoring')
            ->expectsOutputToContain('Cannot reach host.')
            ->doesntExpectOutputToContain('super-secret-value')
            ->assertExitCode(0);

        $this->assertDatabaseHas('mikrotik_pull_monitoring_runs', [
            'mikrotik_device_id' => $device->id,
            'status' => 'failed',
            'error_code' => 'cannot_reach_host',
            'error_message' => 'Cannot reach host.',
        ]);

        $device->refresh();
        $this->assertSame('failed', $device->pull_monitoring_last_status);
        $this->assertSame(1, $device->pull_monitoring_consecutive_failures);
        $this->assertSame('Cannot reach host.', $device->pull_monitoring_last_error);
        $this->assertSame('online', $device->status);
    }

    public function test_missing_connection_settings_are_skipped_safely(): void
    {
        [, , $device] = $this->network();
        $device->update([
            'username' => '',
            'pull_monitoring_enabled' => true,
            'pull_monitoring_next_run_at' => now()->subMinute(),
        ]);

        $this->artisan('macho:pull-monitor-device', ['mikrotikDevice' => $device->id])
            ->expectsOutputToContain('host, port, or username is missing')
            ->assertExitCode(0);

        $this->assertDatabaseHas('mikrotik_pull_monitoring_runs', [
            'mikrotik_device_id' => $device->id,
            'status' => 'skipped',
            'error_code' => 'missing_connection_settings',
        ]);
        $this->assertDatabaseCount('scan_results', 0);
    }

    public function test_device_command_can_run_one_gateway(): void
    {
        [, , $device] = $this->network();
        $device->update([
            'pull_monitoring_enabled' => true,
            'pull_monitoring_next_run_at' => now()->addDay(),
        ]);

        $this->artisan('macho:pull-monitor-device', ['mikrotikDevice' => $device->id])
            ->expectsOutputToContain('Scheduled pull scan completed.')
            ->expectsOutputToContain('scan_result_id:')
            ->assertExitCode(0);

        $this->assertDatabaseHas('mikrotik_pull_monitoring_runs', [
            'mikrotik_device_id' => $device->id,
            'status' => 'succeeded',
        ]);
    }

    public function test_limit_option_caps_due_runs(): void
    {
        [, $site, $first] = $this->network();
        $second = $this->device($site, ['name' => 'Second Pull']);

        foreach ([$first, $second] as $device) {
            $device->update([
                'pull_monitoring_enabled' => true,
                'pull_monitoring_next_run_at' => now()->subMinute(),
            ]);
        }

        $this->artisan('macho:run-pull-monitoring', ['--limit' => 1])
            ->expectsOutputToContain('Succeeded: 1')
            ->assertExitCode(0);

        $this->assertDatabaseCount('mikrotik_pull_monitoring_runs', 1);
        $this->assertDatabaseCount('scan_results', 1);
    }

    public function test_viewer_cannot_manage_pull_monitoring(): void
    {
        [$user, $site, $device] = $this->network();
        $user->update(['role' => 'viewer']);

        $this->actingAs($user)
            ->patch(route('mikrotik-devices.pull-monitoring.update', [$site, $device]), [
                'pull_action' => 'enable',
                'pull_monitoring_interval_minutes' => 60,
            ])
            ->assertForbidden();

        $this->assertFalse($device->fresh()->pull_monitoring_enabled);
    }

    private function network(string $company = 'TestCo'): array
    {
        $account = Account::create([
            'company_name' => $company,
            'status' => 'trial',
        ]);

        $user = User::factory()->create([
            'account_id' => $account->id,
            'role' => 'owner',
            'email_verified_at' => now(),
        ]);

        $site = Site::create([
            'account_id' => $account->id,
            'name' => $company . ' Site',
            'status' => 'active',
        ]);

        $device = $this->device($site);

        return [$user, $site, $device];
    }

    private function device(Site $site, array $overrides = []): MikrotikDevice
    {
        return MikrotikDevice::create(array_merge([
            'account_id' => $site->account_id,
            'site_id' => $site->id,
            'name' => 'Main MikroTik',
            'host' => '192.168.88.1',
            'ssh_port' => 22,
            'username' => 'macho_read',
            'encrypted_password' => null,
            'connection_type' => 'ssh',
            'status' => 'online',
            'pull_monitoring_enabled' => false,
            'pull_monitoring_interval_minutes' => 60,
        ], $overrides));
    }
}
