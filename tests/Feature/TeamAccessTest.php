<?php

namespace Tests\Feature;

use App\Models\AccessPoint;
use App\Models\Account;
use App\Models\DetectedDevice;
use App\Models\MikrotikDevice;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class TeamAccessTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_owner_can_view_team_page(): void
    {
        [$owner] = $this->createAccountWithUser('owner');

        $this->actingAs($owner)
            ->get(route('team.index'))
            ->assertOk()
            ->assertSee('Team')
            ->assertSee($owner->email);
    }

    public function test_owner_can_create_team_member(): void
    {
        [$owner, $account] = $this->createAccountWithUser('owner');

        $this->actingAs($owner)
            ->post(route('team.store'), [
                'name' => 'New Technician',
                'email' => 'tech@example.com',
                'role' => 'technician',
                'password' => 'temporary-password',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('users', [
            'account_id' => $account->id,
            'email' => 'tech@example.com',
            'role' => 'technician',
        ]);
    }

    public function test_admin_can_create_technician_and_viewer_but_cannot_change_owner(): void
    {
        [$owner, $account] = $this->createAccountWithUser('owner');
        $admin = $this->createUser($account, 'admin', 'admin@example.com');

        $this->actingAs($admin)
            ->post(route('team.store'), [
                'name' => 'Field Tech',
                'email' => 'field@example.com',
                'role' => 'technician',
                'password' => 'temporary-password',
            ])
            ->assertRedirect();

        $this->actingAs($admin)
            ->post(route('team.store'), [
                'name' => 'Read Only',
                'email' => 'viewer@example.com',
                'role' => 'viewer',
                'password' => 'temporary-password',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('users', ['email' => 'field@example.com', 'role' => 'technician']);
        $this->assertDatabaseHas('users', ['email' => 'viewer@example.com', 'role' => 'viewer']);

        $this->actingAs($admin)
            ->patch(route('team.update', $owner), ['role' => 'admin'])
            ->assertForbidden();
    }

    public function test_technician_cannot_access_team_page(): void
    {
        [, $account] = $this->createAccountWithUser('owner');
        $technician = $this->createUser($account, 'technician', 'technician@example.com');

        $this->actingAs($technician)
            ->get(route('team.index'))
            ->assertForbidden();
    }

    public function test_viewer_cannot_perform_scan_test_confirm_or_write_actions(): void
    {
        [, $account] = $this->createAccountWithUser('owner');
        $viewer = $this->createUser($account, 'viewer', 'viewer@example.com');
        [$site, $device] = $this->createSiteAndDevice($account);
        $detectedDevice = $this->createDetectedDevice($account, $site, $device);
        $accessPoint = $this->createAccessPoint($account, $site, $device);

        $this->actingAs($viewer)
            ->post(route('mikrotik-devices.test', [$site, $device]))
            ->assertForbidden();

        $this->actingAs($viewer)
            ->post(route('mikrotik-devices.free-scan', [$site, $device]))
            ->assertForbidden();

        $this->actingAs($viewer)
            ->post(route('detected-devices.confirm-ap', $detectedDevice), [
                'name' => 'Confirmed AP',
            ])
            ->assertForbidden();

        $this->actingAs($viewer)
            ->post(route('sites.store'), [
                'name' => 'Viewer Site',
            ])
            ->assertForbidden();

        $this->actingAs($viewer)
            ->patch(route('access-points.update', $accessPoint), [
                'name' => 'Viewer Rename',
                'location' => 'Pole 9',
                'status' => 'online',
            ])
            ->assertForbidden();
    }

    public function test_technician_can_run_scan_for_aps(): void
    {
        config(['services.mikrotik.scanner_mode' => 'mock']);

        [, $account] = $this->createAccountWithUser('owner');
        $technician = $this->createUser($account, 'technician', 'technician-scan@example.com');
        [$site, $device] = $this->createSiteAndDevice($account);

        $this->actingAs($technician)
            ->post(route('mikrotik-devices.free-scan', [$site, $device]))
            ->assertRedirect();

        $this->assertDatabaseHas('scan_results', [
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'scan_status' => 'success',
        ]);
    }

    public function test_viewer_can_view_reports_but_cannot_update_ap_metadata(): void
    {
        [, $account] = $this->createAccountWithUser('owner');
        $viewer = $this->createUser($account, 'viewer', 'viewer-reports@example.com');
        [$site, $device] = $this->createSiteAndDevice($account);
        $accessPoint = $this->createAccessPoint($account, $site, $device);

        $this->actingAs($viewer)
            ->get(route('reports.index'))
            ->assertOk()
            ->assertSee('Reports Center');

        $this->actingAs($viewer)
            ->patch(route('access-points.update', $accessPoint), [
                'name' => 'Viewer Rename',
                'location' => 'Pole 2',
                'status' => 'online',
            ])
            ->assertForbidden();
    }

    public function test_cross_account_team_access_is_blocked(): void
    {
        [$owner] = $this->createAccountWithUser('owner');
        [, $otherAccount] = $this->createAccountWithUser('owner', 'OtherCo');
        $otherMember = $this->createUser($otherAccount, 'technician', 'other-tech@example.com');

        $this->actingAs($owner)
            ->patch(route('team.update', $otherMember), ['role' => 'viewer'])
            ->assertForbidden();

        $this->actingAs($owner)
            ->delete(route('team.destroy', $otherMember))
            ->assertForbidden();
    }

    private function createAccountWithUser(string $role, string $companyName = 'TestCo'): array
    {
        $account = Account::create([
            'company_name' => $companyName,
            'status' => 'trial',
        ]);

        $user = $this->createUser($account, $role, strtolower($companyName).'-'.$role.'@example.com');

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

    private function createSiteAndDevice(Account $account): array
    {
        $site = Site::create([
            'account_id' => $account->id,
            'name' => $account->company_name.' Site',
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

    private function createDetectedDevice(Account $account, Site $site, MikrotikDevice $device): DetectedDevice
    {
        $scan = ScanResult::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'scan_type' => 'manual_scan',
            'scan_status' => 'success',
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        return DetectedDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'scan_result_id' => $scan->id,
            'mac_address' => 'AA:BB:CC:60:00:01',
            'vendor' => 'TP-Link',
            'source_bridge' => true,
            'source_dhcp' => true,
            'source_arp' => true,
            'dhcp_ip' => '192.168.88.10',
            'dhcp_hostname' => 'ap-10',
            'arp_ip' => '192.168.88.10',
            'confidence_score' => 90,
            'device_category' => 'likely_ap',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'ignored' => false,
        ]);
    }

    private function createAccessPoint(Account $account, Site $site, MikrotikDevice $device): AccessPoint
    {
        return AccessPoint::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'name' => 'Main AP',
            'mac_address' => 'AA:BB:CC:70:00:01',
            'vendor' => 'TP-Link',
            'location' => 'Pole 1',
            'status' => 'online',
            'confirmed' => true,
            'manually_added' => false,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }
}
