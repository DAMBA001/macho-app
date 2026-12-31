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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_viewer_cannot_post_patch_or_delete_key_operational_actions(): void
    {
        [$owner, $account] = $this->createAccountWithUser('owner');
        $viewer = $this->createUser($account, 'viewer', 'viewer-hardening@example.com');
        [$site, $device] = $this->createSiteAndDevice($account);
        $scan = $this->createScan($account, $site, $device);
        $detectedDevice = $this->createDetectedDevice($account, $site, $device, $scan);
        $accessPoint = $this->createAccessPoint($account, $site, $device);
        $chain = $this->createChain($account, $site, $device);
        $node = $this->createChainNode($account, $site, $chain, $accessPoint);
        $alert = $this->createAlert($account, $site, $device);

        $this->actingAs($viewer)->post(route('sites.store'), ['name' => 'Blocked Site'])->assertForbidden();
        $this->actingAs($viewer)->post(route('mikrotik-devices.store', $site), [
            'name' => 'Blocked Router',
            'host' => '192.168.88.2',
            'ssh_port' => 22,
            'username' => 'admin',
            'connection_type' => 'ssh',
        ])->assertForbidden();
        $this->actingAs($viewer)->post(route('mikrotik-devices.test', [$site, $device]))->assertForbidden();
        $this->actingAs($viewer)->post(route('mikrotik-devices.free-scan', [$site, $device]))->assertForbidden();
        $this->actingAs($viewer)->patch(route('mikrotik-devices.monitoring.update', [$site, $device]), [
            'monitoring_action' => 'enable',
            'scan_interval_minutes' => 60,
        ])->assertForbidden();
        $this->actingAs($viewer)->post(route('detected-devices.confirm-ap', $detectedDevice))->assertForbidden();
        $this->actingAs($viewer)->post(route('detected-devices.ignore', $detectedDevice))->assertForbidden();
        $this->actingAs($viewer)->patch(route('access-points.update', $accessPoint), [
            'name' => 'Blocked AP',
            'status' => 'online',
        ])->assertForbidden();
        $this->actingAs($viewer)->post(route('chains.store'), [
            'name' => 'Blocked Chain',
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'status' => 'active',
        ])->assertForbidden();
        $this->actingAs($viewer)->patch(route('chains.update', $chain), [
            'name' => 'Blocked Chain',
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'status' => 'active',
        ])->assertForbidden();
        $this->actingAs($viewer)->post(route('chains.nodes.store', $chain), [
            'access_point_id' => $accessPoint->id,
        ])->assertForbidden();
        $this->actingAs($viewer)->delete(route('chains.nodes.destroy', [$chain, $node]))->assertForbidden();
        $this->actingAs($viewer)->post(route('chains.fault-check', $chain))->assertForbidden();
        $this->actingAs($viewer)->post(route('alerts.read', $alert))->assertForbidden();
        $this->actingAs($viewer)->post(route('team.store'), [
            'name' => 'Blocked User',
            'email' => 'blocked@example.com',
            'role' => 'viewer',
            'password' => 'temporary-password',
        ])->assertForbidden();

        $this->assertDatabaseMissing('sites', [
            'account_id' => $account->id,
            'name' => 'Blocked Site',
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $owner->id,
            'role' => 'owner',
        ]);
    }

    public function test_technician_and_admin_cannot_access_owner_only_billing(): void
    {
        [, $account] = $this->createAccountWithUser('owner');
        $technician = $this->createUser($account, 'technician', 'tech-billing@example.com');
        $admin = $this->createUser($account, 'admin', 'admin-billing@example.com');

        $this->actingAs($technician)->get(route('billing.index'))->assertForbidden();
        $this->actingAs($technician)->get(route('team.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('billing.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('team.index'))->assertOk();
    }

    public function test_cross_account_reads_are_forbidden_or_scoped(): void
    {
        [$owner] = $this->createAccountWithUser('owner');
        [, $otherAccount] = $this->createAccountWithUser('owner', 'OtherCo');
        [$otherSite, $otherDevice] = $this->createSiteAndDevice($otherAccount, 'Other Site');
        $otherScan = $this->createScan($otherAccount, $otherSite, $otherDevice);
        $otherAccessPoint = $this->createAccessPoint($otherAccount, $otherSite, $otherDevice, 'Other AP');
        $otherChain = $this->createChain($otherAccount, $otherSite, $otherDevice, 'Other Chain');
        $otherAlert = $this->createAlert($otherAccount, $otherSite, $otherDevice, 'Other Alert');
        $this->createFault($otherAccount, $otherSite, $otherDevice, $otherScan, $otherChain, 'Other Fault Action');

        $this->actingAs($owner)->get(route('sites.show', $otherSite))->assertNotFound();
        $this->actingAs($owner)->get(route('scan-results.show', $otherScan))->assertNotFound();
        $this->actingAs($owner)->get(route('access-points.show', $otherAccessPoint))->assertNotFound();
        $this->actingAs($owner)->get(route('chains.show', $otherChain))->assertNotFound();
        $this->actingAs($owner)->post(route('alerts.read', $otherAlert))->assertNotFound();

        $this->actingAs($owner)->get(route('reports.access-points'))->assertOk()->assertDontSee('Other AP');
        $this->actingAs($owner)->get(route('reports.scans'))->assertOk()->assertDontSee('Other Site');
        $this->actingAs($owner)->get(route('reports.faults'))->assertOk()->assertDontSee('Other Fault Action');
        $this->actingAs($owner)->get(route('alerts.index'))->assertOk()->assertDontSee('Other Alert');
        $this->actingAs($owner)->get(route('faults.index'))->assertOk()->assertDontSee('Other Fault Action');
    }

    public function test_operational_action_routes_are_rate_limited(): void
    {
        config(['services.mikrotik.scanner_mode' => 'mock']);

        [$owner, $account] = $this->createAccountWithUser('owner');
        [$site, $device] = $this->createSiteAndDevice($account);

        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($owner)
                ->post(route('mikrotik-devices.test', [$site, $device]))
                ->assertRedirect();
        }

        $this->actingAs($owner)
            ->post(route('mikrotik-devices.test', [$site, $device]))
            ->assertStatus(429);

        RateLimiter::clear($this->limiterKey($owner, 'mikrotik-devices.test'));
    }

    public function test_mikrotik_password_is_encrypted_and_not_rendered(): void
    {
        [$owner, $account] = $this->createAccountWithUser('owner');
        [$site, $device] = $this->createSiteAndDevice($account);

        $device->update(['encrypted_password' => 'super-secret-router-password']);
        $rawPassword = DB::table('mikrotik_devices')
            ->where('id', $device->id)
            ->value('encrypted_password');

        $this->assertNotSame('super-secret-router-password', $rawPassword);

        $this->actingAs($owner)
            ->get(route('sites.show', $site))
            ->assertOk()
            ->assertDontSee('super-secret-router-password');
    }

    private function limiterKey(User $user, string $routeName): string
    {
        return $user->id.'|'.$routeName.'|127.0.0.1';
    }

    private function createAccountWithUser(string $role, string $companyName = 'TestCo'): array
    {
        $account = Account::create([
            'company_name' => $companyName,
            'status' => 'trial',
        ]);

        $user = $this->createUser($account, $role, strtolower($companyName).'-'.$role.'-hardening@example.com');

        if ($role === 'owner') {
            $account->update(['owner_user_id' => $user->id]);
        }

        return [$user, $account];
    }

    private function createUser(Account $account, string $role, string $email): User
    {
        return User::factory()->create([
            'account_id' => $account->id,
            'name' => ucfirst($role).' User',
            'email' => $email,
            'role' => $role,
            'email_verified_at' => now(),
        ]);
    }

    private function createSiteAndDevice(Account $account, string $siteName = 'Main Site'): array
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

    private function createScan(Account $account, Site $site, MikrotikDevice $device): ScanResult
    {
        return ScanResult::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'scan_type' => 'manual_scan',
            'scan_status' => 'success',
            'started_at' => now(),
            'finished_at' => now(),
        ]);
    }

    private function createDetectedDevice(Account $account, Site $site, MikrotikDevice $device, ScanResult $scan): DetectedDevice
    {
        return DetectedDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'scan_result_id' => $scan->id,
            'mac_address' => 'AA:BB:CC:80:00:01',
            'vendor' => 'TP-Link',
            'source_bridge' => true,
            'source_dhcp' => true,
            'source_arp' => true,
            'dhcp_ip' => '192.168.88.20',
            'dhcp_hostname' => 'ap-20',
            'arp_ip' => '192.168.88.20',
            'confidence_score' => 90,
            'device_category' => 'likely_ap',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'ignored' => false,
        ]);
    }

    private function createAccessPoint(
        Account $account,
        Site $site,
        MikrotikDevice $device,
        string $name = 'Main AP'
    ): AccessPoint {
        return AccessPoint::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'name' => $name,
            'mac_address' => sprintf('AA:BB:CC:90:%02X:%02X', ($account->id >> 8) & 0xFF, $account->id & 0xFF),
            'vendor' => 'TP-Link',
            'location' => 'Pole 1',
            'status' => 'online',
            'confirmed' => true,
            'manually_added' => false,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    private function createChain(
        Account $account,
        Site $site,
        MikrotikDevice $device,
        string $name = 'Main Chain'
    ): Chain {
        return Chain::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'name' => $name,
            'description' => 'Security test chain',
            'sort_order' => 1,
            'status' => 'active',
        ]);
    }

    private function createChainNode(Account $account, Site $site, Chain $chain, AccessPoint $accessPoint): ChainNode
    {
        return ChainNode::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'chain_id' => $chain->id,
            'access_point_id' => $accessPoint->id,
            'position' => 1,
        ]);
    }

    private function createAlert(
        Account $account,
        Site $site,
        MikrotikDevice $device,
        string $title = 'Security Alert'
    ): Event {
        return Event::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'event_type' => 'test_alert',
            'severity' => 'warning',
            'is_alert' => true,
            'title' => $title,
            'message' => $title.' message',
        ]);
    }

    private function createFault(
        Account $account,
        Site $site,
        MikrotikDevice $device,
        ScanResult $scan,
        Chain $chain,
        string $suggestedAction
    ): FaultDetection {
        return FaultDetection::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'scan_result_id' => $scan->id,
            'chain_id' => $chain->id,
            'fault_type' => 'chain_break',
            'severity' => 'critical',
            'affected_ap_ids_json' => [],
            'suggested_action' => $suggestedAction,
            'confidence_score' => 90,
            'status' => 'open',
        ]);
    }
}
