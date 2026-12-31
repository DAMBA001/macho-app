<?php

namespace Tests\Feature;

use App\Models\AccessPoint;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class AccessPointInventoryTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_user_can_view_only_own_access_points_in_inventory(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [, $otherAccount] = $this->createUserAndAccount('OtherCo');

        $ownAccessPoint = $this->createAccessPoint($account, 'Own AP', 'AA:BB:CC:00:00:01');
        $otherAccessPoint = $this->createAccessPoint($otherAccount, 'Other AP', 'AA:BB:CC:00:00:02');

        $response = $this->actingAs($user)
            ->get(route('access-points.index'));

        $response->assertOk();
        $response->assertSee($ownAccessPoint->name);
        $response->assertDontSee($otherAccessPoint->name);
    }

    public function test_the_empty_inventory_renders_for_every_role(): void
    {
        [$owner, $account] = $this->createUserAndAccount();
        $owner->forceFill(['role' => 'owner'])->save();
        $technician = User::factory()->create(['account_id' => $account->id, 'role' => 'technician', 'email_verified_at' => now()]);

        $this->actingAs($owner)->get(route('access-points.index'))
            ->assertOk()
            ->assertSee('No confirmed APs yet')
            ->assertSee('Open Guided Setup');

        $this->actingAs($technician)->get(route('access-points.index'))
            ->assertOk()
            ->assertSee('No confirmed APs yet')
            ->assertDontSee('Open Guided Setup');
    }

    public function test_user_can_open_and_update_own_access_point(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        $accessPoint = $this->createAccessPoint($account, 'Market AP', 'AA:BB:CC:00:00:03');

        $this->actingAs($user)
            ->get(route('access-points.show', $accessPoint))
            ->assertOk()
            ->assertSee('Market AP')
            ->assertSee('AA:BB:CC:00:00:03');

        $response = $this->actingAs($user)
            ->patch(route('access-points.update', $accessPoint), [
                'name' => 'Market Entrance AP',
                'location' => 'Market entrance pole',
                'notes' => 'Confirmed from first scan.',
                'status' => 'online',
            ]);

        $response->assertRedirect(route('access-points.show', $accessPoint));
        $response->assertSessionHas('success', 'Access point updated successfully.');

        $this->assertDatabaseHas('access_points', [
            'id' => $accessPoint->id,
            'name' => 'Market Entrance AP',
            'location' => 'Market entrance pole',
            'notes' => 'Confirmed from first scan.',
            'status' => 'online',
        ]);
    }

    public function test_user_cannot_open_or_update_another_accounts_access_point(): void
    {
        [$user] = $this->createUserAndAccount();
        [, $otherAccount] = $this->createUserAndAccount('OtherCo');
        $otherAccessPoint = $this->createAccessPoint($otherAccount, 'Other AP', 'AA:BB:CC:00:00:04');

        $this->actingAs($user)
            ->get(route('access-points.show', $otherAccessPoint))
            ->assertNotFound();

        $this->actingAs($user)
            ->patch(route('access-points.update', $otherAccessPoint), [
                'name' => 'Changed',
                'location' => null,
                'notes' => null,
                'status' => 'online',
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('access_points', [
            'id' => $otherAccessPoint->id,
            'name' => 'Other AP',
        ]);
    }

    public function test_site_filter_is_account_scoped(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [, $otherAccount] = $this->createUserAndAccount('OtherCo');

        $ownAccessPoint = $this->createAccessPoint($account, 'Own Site AP', 'AA:BB:CC:00:00:05');
        $otherAccessPoint = $this->createAccessPoint($otherAccount, 'Other Site AP', 'AA:BB:CC:00:00:06');

        $this->actingAs($user)
            ->get(route('access-points.index', ['site' => $ownAccessPoint->site_id]))
            ->assertOk()
            ->assertSee($ownAccessPoint->name)
            ->assertDontSee($otherAccessPoint->name);

        $this->actingAs($user)
            ->get(route('access-points.index', ['site' => $otherAccessPoint->site_id]))
            ->assertNotFound();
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

    private function createAccessPoint(Account $account, string $name, string $macAddress): AccessPoint
    {
        $site = Site::create([
            'account_id' => $account->id,
            'name' => $name.' Site',
            'status' => 'active',
        ]);

        $device = MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => $name.' MikroTik',
            'host' => '192.168.88.1',
            'ssh_port' => 22,
            'username' => 'admin',
            'encrypted_password' => null,
            'connection_type' => 'ssh',
            'status' => 'online',
        ]);

        return AccessPoint::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'name' => $name,
            'mac_address' => $macAddress,
            'vendor' => 'TP-Link',
            'status' => 'online',
            'confirmed' => true,
            'manually_added' => false,
            'first_seen_at' => now()->subDay(),
            'last_seen_at' => now(),
        ]);
    }
}
