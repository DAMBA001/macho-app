<?php

namespace Tests\Feature;

use App\Models\AccessPoint;
use App\Models\Account;
use App\Models\Chain;
use App\Models\ChainNode;
use App\Models\MikrotikDevice;
use App\Models\Plan;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class MonitoringTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.mikrotik.scanner_mode' => 'mock']);
    }

    public function test_starter_plan_cannot_enable_monitoring_when_continuous_monitoring_is_false(): void
    {
        [$user, $account] = $this->createSubscribedUser(false);
        $site = $this->createSite($account);
        $device = $this->createMikrotik($account, $site);

        $this->actingAs($user)
            ->patch(route('mikrotik-devices.monitoring.update', [$site, $device]), [
                'monitoring_action' => 'enable',
                'scan_interval_minutes' => 60,
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertFalse($device->fresh()->monitoring_enabled);
    }

    public function test_growth_or_pro_plan_can_enable_monitoring_when_continuous_monitoring_is_true(): void
    {
        [$user, $account] = $this->createSubscribedUser(true);
        $site = $this->createSite($account);
        $device = $this->createMikrotik($account, $site);

        $this->actingAs($user)
            ->patch(route('mikrotik-devices.monitoring.update', [$site, $device]), [
                'monitoring_action' => 'enable',
                'scan_interval_minutes' => 30,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $device->refresh();

        $this->assertTrue($device->monitoring_enabled);
        $this->assertSame(30, $device->scan_interval_minutes);
        $this->assertNotNull($device->next_scheduled_scan_at);
    }

    public function test_command_only_scans_due_mikrotiks(): void
    {
        [, $account] = $this->createSubscribedUser(true);
        $site = $this->createSite($account);
        $dueDevice = $this->createMikrotik($account, $site, [
            'name' => 'Due MikroTik',
            'monitoring_enabled' => true,
            'next_scheduled_scan_at' => now()->subMinute(),
        ]);
        $notDueDevice = $this->createMikrotik($account, $site, [
            'name' => 'Future MikroTik',
            'monitoring_enabled' => true,
            'next_scheduled_scan_at' => now()->addHour(),
        ]);

        $this->artisan('macho:run-monitoring-scans')
            ->expectsOutputToContain('Scanned: 1')
            ->assertExitCode(0);

        $this->assertDatabaseHas('scan_results', [
            'mikrotik_device_id' => $dueDevice->id,
            'scan_type' => 'scheduled_scan',
            'scan_status' => 'success',
        ]);
        $this->assertDatabaseMissing('scan_results', [
            'mikrotik_device_id' => $notDueDevice->id,
            'scan_type' => 'scheduled_scan',
        ]);
    }

    public function test_command_skips_not_due_mikrotiks(): void
    {
        [, $account] = $this->createSubscribedUser(true);
        $site = $this->createSite($account);
        $this->createMikrotik($account, $site, [
            'monitoring_enabled' => true,
            'next_scheduled_scan_at' => now()->addMinutes(15),
        ]);

        $this->artisan('macho:run-monitoring-scans')
            ->expectsOutput('Monitoring scans complete. Scanned: 0, failed: 0, skipped: 0.')
            ->assertExitCode(0);

        $this->assertDatabaseCount('scan_results', 0);
    }

    public function test_monitoring_scan_creates_scan_result(): void
    {
        [, $account] = $this->createSubscribedUser(true);
        $site = $this->createSite($account);
        $device = $this->createMikrotik($account, $site, [
            'monitoring_enabled' => true,
            'next_scheduled_scan_at' => now()->subMinute(),
        ]);

        $this->artisan('macho:run-monitoring-scans')->assertExitCode(0);

        $this->assertDatabaseHas('scan_results', [
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'scan_type' => 'scheduled_scan',
            'scan_status' => 'success',
        ]);
        $this->assertDatabaseCount('free_scan_attempts', 0);
    }

    public function test_monitoring_scan_triggers_fault_detection_and_alerts(): void
    {
        [, $account] = $this->createSubscribedUser(true);
        $site = $this->createSite($account);
        $device = $this->createMikrotik($account, $site, [
            'monitoring_enabled' => true,
            'next_scheduled_scan_at' => now()->subMinute(),
        ]);
        $accessPoint = $this->createAccessPoint($account, $site, $device, '00:11:22:33:44:55');
        $chain = Chain::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'name' => 'Main Chain',
            'status' => 'active',
            'sort_order' => 1,
        ]);

        ChainNode::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'chain_id' => $chain->id,
            'access_point_id' => $accessPoint->id,
            'position' => 1,
        ]);

        $this->artisan('macho:run-monitoring-scans')->assertExitCode(0);

        $this->assertDatabaseHas('fault_detections', [
            'account_id' => $account->id,
            'site_id' => $site->id,
            'chain_id' => $chain->id,
            'status' => 'open',
        ]);
        $this->assertDatabaseHas('events', [
            'account_id' => $account->id,
            'is_alert' => true,
            'read_at' => null,
        ]);
    }

    private function createSubscribedUser(bool $continuousMonitoring): array
    {
        $account = Account::create([
            'company_name' => 'TestCo',
            'status' => 'trial',
        ]);

        $user = User::factory()->create([
            'account_id' => $account->id,
            'email_verified_at' => now(),
        ]);

        $plan = Plan::create([
            'name' => $continuousMonitoring ? 'Growth' : 'Starter',
            'slug' => 'plan_' . uniqid(),
            'monthly_price' => $continuousMonitoring ? 120000 : 50000,
            'currency' => 'UGX',
            'max_sites' => 10,
            'max_mikrotiks' => 10,
            'max_aps' => 200,
            'supports_continuous_monitoring' => $continuousMonitoring,
            'supports_alerts' => true,
            'supports_reports' => false,
            'is_active' => true,
        ]);

        Subscription::create([
            'account_id' => $account->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now(),
            'renews_at' => now()->addMonth(),
        ]);

        return [$user, $account, $plan];
    }

    private function createSite(Account $account): Site
    {
        return Site::create([
            'account_id' => $account->id,
            'name' => 'Main Site',
            'status' => 'active',
        ]);
    }

    private function createMikrotik(Account $account, Site $site, array $overrides = []): MikrotikDevice
    {
        return MikrotikDevice::create(array_merge([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => 'Main MikroTik',
            'host' => '192.168.88.1',
            'ssh_port' => 22,
            'username' => 'admin',
            'encrypted_password' => null,
            'connection_type' => 'ssh',
            'status' => 'online',
            'monitoring_enabled' => false,
            'scan_interval_minutes' => 60,
            'next_scheduled_scan_at' => null,
        ], $overrides));
    }

    private function createAccessPoint(Account $account, Site $site, MikrotikDevice $device, string $macAddress): AccessPoint
    {
        return AccessPoint::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'name' => 'Missing AP',
            'mac_address' => $macAddress,
            'vendor' => 'Unknown',
            'status' => 'online',
            'confirmed' => true,
            'manually_added' => false,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }
}
