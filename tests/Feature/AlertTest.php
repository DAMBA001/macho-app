<?php

namespace Tests\Feature;

use App\Models\AccessPoint;
use App\Models\Account;
use App\Models\Chain;
use App\Models\ChainNode;
use App\Models\DetectedDevice;
use App\Models\MikrotikDevice;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\User;
use App\Services\AlertService;
use App\Services\FaultDetectionService;
use App\Services\MikrotikScannerService;
use App\Services\MikrotikScanParserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class AlertTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_alerts_page_shows_only_current_account_alerts(): void
    {
        [$user, $account, $site] = $this->createUserAccountAndSite('OwnCo');
        [, $otherAccount, $otherSite] = $this->createUserAccountAndSite('OtherCo');

        app(AlertService::class)->createAlert(
            $account->id,
            $site->id,
            'chain_break',
            'critical',
            'Own Alert',
            'Own alert message'
        );

        app(AlertService::class)->createAlert(
            $otherAccount->id,
            $otherSite->id,
            'chain_break',
            'critical',
            'Other Alert',
            'Other alert message'
        );

        $this->actingAs($user)
            ->get(route('alerts.index'))
            ->assertOk()
            ->assertSee('Own Alert')
            ->assertDontSee('Other Alert')
            ->assertSee('In-app alerts are active')
            ->assertSee('External Email, WhatsApp, SMS, and push notifications are planned but not connected yet')
            ->assertSee('Unread critical alerts')
            ->assertSee('Fault detected / likely chain break')
            ->assertSee('Notification settings');
    }

    public function test_alert_unread_count_works(): void
    {
        [, $account, $site] = $this->createUserAccountAndSite();
        $alerts = app(AlertService::class);

        $read = $alerts->createAlert($account->id, $site->id, 'ap_missing', 'warning', 'Read Alert', 'Read message');
        $alerts->createAlert($account->id, $site->id, 'chain_break', 'critical', 'Unread Alert', 'Unread message');
        $alerts->markRead($read);

        $this->assertSame(1, $alerts->unreadCount($account));
    }

    public function test_user_can_mark_one_alert_read(): void
    {
        [$user, $account, $site] = $this->createUserAccountAndSite();
        $alert = app(AlertService::class)->createAlert(
            $account->id,
            $site->id,
            'ap_missing',
            'warning',
            'AP missing',
            'Check AP power.'
        );

        $this->actingAs($user)
            ->post(route('alerts.read', $alert))
            ->assertRedirect();

        $this->assertNotNull($alert->fresh()->read_at);
    }

    public function test_user_can_mark_all_alerts_read(): void
    {
        [$user, $account, $site] = $this->createUserAccountAndSite();
        $alerts = app(AlertService::class);

        $alerts->createAlert($account->id, $site->id, 'ap_missing', 'warning', 'Alert A', 'Message A');
        $alerts->createAlert($account->id, $site->id, 'chain_break', 'critical', 'Alert B', 'Message B');

        $this->actingAs($user)
            ->post(route('alerts.read-all'))
            ->assertRedirect();

        $this->assertSame(0, $alerts->unreadCount($account));
    }

    public function test_viewer_does_not_see_alert_mutation_actions(): void
    {
        [$user, $account, $site] = $this->createUserAccountAndSite();
        $user->update(['role' => 'viewer']);

        app(AlertService::class)->createAlert(
            $account->id,
            $site->id,
            'ap_missing',
            'warning',
            'AP missing',
            'Check AP power.'
        );

        $this->actingAs($user)
            ->get(route('alerts.index'))
            ->assertOk()
            ->assertDontSee('Mark all read')
            ->assertDontSee('Mark read');
    }

    public function test_fault_detection_creates_an_alert(): void
    {
        [, $account, $site] = $this->createUserAccountAndSite();
        $mikrotik = $this->createMikrotik($account, $site);
        $accessPoint = $this->createAccessPoint($account, $site, $mikrotik, 'C0:25:E9:10:11:01');
        $chain = Chain::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $mikrotik->id,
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

        $scanResult = ScanResult::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $mikrotik->id,
            'scan_type' => 'free_scan',
            'scan_status' => 'success',
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        app(FaultDetectionService::class)->detectForScan($scanResult);

        $this->assertDatabaseHas('events', [
            'account_id' => $account->id,
            'event_type' => 'chain_break',
            'is_alert' => true,
            'read_at' => null,
        ]);
    }

    public function test_test_connection_failure_creates_an_alert(): void
    {
        config(['services.mikrotik.scanner_mode' => 'real']);

        [$user, $account, $site] = $this->createUserAccountAndSite();
        $mikrotik = $this->createMikrotik($account, $site);

        $this->app->instance(
            MikrotikScannerService::class,
            new class(app(MikrotikScanParserService::class)) extends MikrotikScannerService {
                public function testConnection(MikrotikDevice $device): array
                {
                    return [
                        'success' => false,
                        'error' => 'Connection refused. SSH may be disabled or wrong port.',
                    ];
                }
            }
        );

        $this->actingAs($user)
            ->post(route('mikrotik-devices.test', [$site, $mikrotik]))
            ->assertRedirect(route('sites.show', $site))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('events', [
            'account_id' => $account->id,
            'event_type' => 'mikrotik_test_failed',
            'is_alert' => true,
            'read_at' => null,
        ]);
    }

    private function createUserAccountAndSite(string $companyName = 'TestCo'): array
    {
        $account = Account::create([
            'company_name' => $companyName,
            'status' => 'trial',
        ]);

        $user = User::factory()->create([
            'account_id' => $account->id,
            'email_verified_at' => now(),
        ]);

        $site = Site::create([
            'account_id' => $account->id,
            'name' => $companyName . ' Site',
            'status' => 'active',
        ]);

        return [$user, $account, $site];
    }

    private function createMikrotik(Account $account, Site $site): MikrotikDevice
    {
        return MikrotikDevice::create([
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
    }

    private function createAccessPoint(Account $account, Site $site, MikrotikDevice $mikrotik, string $macAddress): AccessPoint
    {
        return AccessPoint::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $mikrotik->id,
            'name' => 'Main AP',
            'mac_address' => $macAddress,
            'vendor' => 'TP-Link',
            'status' => 'online',
            'confirmed' => true,
            'manually_added' => false,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }
}
