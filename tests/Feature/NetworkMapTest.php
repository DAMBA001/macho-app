<?php

namespace Tests\Feature;

use App\Models\AccessPoint;
use App\Models\Account;
use App\Models\Chain;
use App\Models\ChainNode;
use App\Models\FaultDetection;
use App\Models\MikrotikDevice;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class NetworkMapTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_chain_detail_page_renders_visual_map_content(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [$site, $device] = $this->createSiteAndDevice($account);
        $chain = $this->createChain($account, $site, $device);
        $ap = $this->createAccessPoint($account, $site, $device, 'AP One', 'AA:BB:CC:00:10:01');
        $this->addNode($account, $site, $chain, $ap, 1);

        $this->actingAs($user)
            ->get(route('chains.show', $chain))
            ->assertOk()
            ->assertSee('Network Map')
            ->assertSee('Gateway')
            ->assertSee('AP One')
            ->assertSee('AA:BB:CC:00:10:01')
            ->assertSee('-&gt;', false);
    }

    public function test_faulted_chain_shows_likely_fault_point(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [$site, $device] = $this->createSiteAndDevice($account);
        $chain = $this->createChain($account, $site, $device);
        $apOne = $this->createAccessPoint($account, $site, $device, 'AP One', 'AA:BB:CC:00:20:01');
        $apTwo = $this->createAccessPoint($account, $site, $device, 'AP Two', 'AA:BB:CC:00:20:02');
        $this->addNode($account, $site, $chain, $apOne, 1);
        $this->addNode($account, $site, $chain, $apTwo, 2);
        $scan = $this->createScanResult($account, $site, $device);

        FaultDetection::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'scan_result_id' => $scan->id,
            'chain_id' => $chain->id,
            'fault_type' => 'chain_break',
            'severity' => 'critical',
            'last_working_ap_id' => $apOne->id,
            'first_missing_ap_id' => $apTwo->id,
            'affected_ap_ids_json' => [],
            'suggested_action' => 'Check AP Two.',
            'confidence_score' => 90,
            'status' => 'open',
        ]);

        $this->actingAs($user)
            ->get(route('chains.show', $chain))
            ->assertOk()
            ->assertSee('Likely break point: AP Two.')
            ->assertSee('Likely fault point')
            ->assertSee('Fault Path');
    }

    public function test_site_page_shows_chain_map_overview(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [$site, $device] = $this->createSiteAndDevice($account);
        $chain = $this->createChain($account, $site, $device, 'Main Road Chain');
        $ap = $this->createAccessPoint($account, $site, $device, 'Market AP', 'AA:BB:CC:00:30:01');
        $this->addNode($account, $site, $chain, $ap, 1);

        $this->actingAs($user)
            ->get(route('sites.show', $site))
            ->assertOk()
            ->assertSee('AP Chains Overview')
            ->assertSee('Main Road Chain')
            ->assertSee('Market AP')
            ->assertSee('Open map');
    }

    public function test_user_cannot_see_another_accounts_chain_map(): void
    {
        [$user] = $this->createUserAndAccount();
        [, $otherAccount] = $this->createUserAndAccount('OtherCo');
        [$otherSite, $otherDevice] = $this->createSiteAndDevice($otherAccount);
        $otherChain = $this->createChain($otherAccount, $otherSite, $otherDevice, 'Other Chain');

        $this->actingAs($user)
            ->get(route('chains.show', $otherChain))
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

    private function createAccessPoint(Account $account, Site $site, MikrotikDevice $device, string $name, string $macAddress): AccessPoint
    {
        return AccessPoint::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'name' => $name,
            'mac_address' => $macAddress,
            'vendor' => 'TP-Link',
            'location' => 'Pole 1',
            'status' => 'online',
            'confirmed' => true,
            'manually_added' => false,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    private function addNode(Account $account, Site $site, Chain $chain, AccessPoint $accessPoint, int $position): ChainNode
    {
        return ChainNode::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'chain_id' => $chain->id,
            'access_point_id' => $accessPoint->id,
            'position' => $position,
        ]);
    }

    private function createScanResult(Account $account, Site $site, MikrotikDevice $device): ScanResult
    {
        return ScanResult::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'scan_type' => 'scheduled_scan',
            'scan_status' => 'success',
            'started_at' => now(),
            'finished_at' => now(),
        ]);
    }
}
