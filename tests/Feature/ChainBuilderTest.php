<?php

namespace Tests\Feature;

use App\Models\AccessPoint;
use App\Models\Account;
use App\Models\Chain;
use App\Models\ChainNode;
use App\Models\MikrotikDevice;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class ChainBuilderTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_user_can_create_view_and_update_own_chain(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [$site, $device] = $this->createSiteAndDevice($account);

        $response = $this->actingAs($user)
            ->post(route('chains.store'), [
                'name' => 'Chain A - Main Road',
                'site_id' => $site->id,
                'mikrotik_device_id' => $device->id,
                'description' => 'Main road AP run',
                'status' => 'active',
            ]);

        $chain = Chain::firstOrFail();

        $response->assertRedirect(route('chains.show', $chain));
        $this->assertDatabaseHas('chains', [
            'id' => $chain->id,
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'name' => 'Chain A - Main Road',
        ]);

        $this->actingAs($user)
            ->get(route('chains.show', $chain))
            ->assertOk()
            ->assertSee('Chain A - Main Road')
            ->assertSee('Source: Main MikroTik');

        $this->actingAs($user)
            ->patch(route('chains.update', $chain), [
                'name' => 'Chain A - Market Side',
                'site_id' => $site->id,
                'mikrotik_device_id' => $device->id,
                'description' => 'Updated notes',
                'status' => 'inactive',
            ])
            ->assertRedirect(route('chains.show', $chain));

        $this->assertDatabaseHas('chains', [
            'id' => $chain->id,
            'name' => 'Chain A - Market Side',
            'status' => 'inactive',
        ]);
    }

    public function test_user_can_add_and_remove_confirmed_aps_in_order(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [$site, $device] = $this->createSiteAndDevice($account);
        $chain = $this->createChain($account, $site, $device);
        $apOne = $this->createAccessPoint($account, $site, $device, 'AP One', 'AA:BB:CC:00:10:01');
        $apTwo = $this->createAccessPoint($account, $site, $device, 'AP Two', 'AA:BB:CC:00:10:02');

        $this->actingAs($user)
            ->post(route('chains.nodes.store', $chain), [
                'access_point_id' => $apOne->id,
            ])
            ->assertSessionHas('success', 'AP added to chain successfully.');

        $this->actingAs($user)
            ->post(route('chains.nodes.store', $chain), [
                'access_point_id' => $apTwo->id,
            ])
            ->assertSessionHas('success', 'AP added to chain successfully.');

        $this->assertDatabaseHas('chain_nodes', [
            'chain_id' => $chain->id,
            'access_point_id' => $apOne->id,
            'position' => 1,
        ]);

        $this->assertDatabaseHas('chain_nodes', [
            'chain_id' => $chain->id,
            'access_point_id' => $apTwo->id,
            'position' => 2,
        ]);

        $this->actingAs($user)
            ->get(route('chains.show', $chain))
            ->assertOk()
            ->assertSee('AP One')
            ->assertSee('AP Two');

        $firstNode = ChainNode::where('access_point_id', $apOne->id)->firstOrFail();

        $this->actingAs($user)
            ->delete(route('chains.nodes.destroy', [$chain, $firstNode]))
            ->assertSessionHas('success', 'AP removed from chain successfully.');

        $this->assertDatabaseMissing('chain_nodes', [
            'chain_id' => $chain->id,
            'access_point_id' => $apOne->id,
        ]);

        $this->assertDatabaseHas('chain_nodes', [
            'chain_id' => $chain->id,
            'access_point_id' => $apTwo->id,
            'position' => 1,
        ]);
    }

    public function test_duplicate_ap_cannot_be_added_to_same_chain(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [$site, $device] = $this->createSiteAndDevice($account);
        $chain = $this->createChain($account, $site, $device);
        $accessPoint = $this->createAccessPoint($account, $site, $device, 'AP One', 'AA:BB:CC:00:20:01');

        $this->actingAs($user)
            ->post(route('chains.nodes.store', $chain), [
                'access_point_id' => $accessPoint->id,
            ]);

        $this->actingAs($user)
            ->post(route('chains.nodes.store', $chain), [
                'access_point_id' => $accessPoint->id,
            ])
            ->assertSessionHas('error', 'This AP is already in this chain.');

        $this->assertDatabaseCount('chain_nodes', 1);
    }

    public function test_cross_account_chain_and_ap_access_is_forbidden(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [$ownSite, $ownDevice] = $this->createSiteAndDevice($account);
        $ownChain = $this->createChain($account, $ownSite, $ownDevice);

        [, $otherAccount] = $this->createUserAndAccount('OtherCo');
        [$otherSite, $otherDevice] = $this->createSiteAndDevice($otherAccount);
        $otherChain = $this->createChain($otherAccount, $otherSite, $otherDevice);
        $otherAccessPoint = $this->createAccessPoint($otherAccount, $otherSite, $otherDevice, 'Other AP', 'AA:BB:CC:00:30:01');

        $this->actingAs($user)
            ->get(route('chains.show', $otherChain))
            ->assertNotFound();

        $this->actingAs($user)
            ->post(route('chains.nodes.store', $ownChain), [
                'access_point_id' => $otherAccessPoint->id,
            ])
            ->assertNotFound();
    }

    public function test_chain_index_only_shows_own_chains(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [$site, $device] = $this->createSiteAndDevice($account);
        $ownChain = $this->createChain($account, $site, $device, 'Own Chain');

        [, $otherAccount] = $this->createUserAndAccount('OtherCo');
        [$otherSite, $otherDevice] = $this->createSiteAndDevice($otherAccount);
        $otherChain = $this->createChain($otherAccount, $otherSite, $otherDevice, 'Other Chain');

        $this->actingAs($user)
            ->get(route('chains.index'))
            ->assertOk()
            ->assertSee($ownChain->name)
            ->assertDontSee($otherChain->name);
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

    private function createSiteAndDevice(Account $account): array
    {
        $site = Site::create([
            'account_id' => $account->id,
            'name' => $account->company_name . ' Site',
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

    private function createChain(Account $account, Site $site, MikrotikDevice $device, string $name = 'Chain A'): Chain
    {
        return Chain::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'name' => $name,
            'description' => 'Test chain',
            'sort_order' => 1,
            'status' => 'active',
        ]);
    }

    private function createAccessPoint(
        Account $account,
        Site $site,
        MikrotikDevice $device,
        string $name,
        string $macAddress
    ): AccessPoint {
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
