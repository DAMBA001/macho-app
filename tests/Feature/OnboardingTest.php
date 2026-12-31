<?php

namespace Tests\Feature;

use App\Models\AccessPoint;
use App\Models\Account;
use App\Models\Chain;
use App\Models\FaultDetection;
use App\Models\MikrotikDevice;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\User;
use App\Services\OnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class OnboardingTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_dashboard_shows_onboarding_checklist(): void
    {
        [$user] = $this->createUserAndAccount();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Getting Started')
            ->assertSee('Create your first site')
            ->assertSee('Add a MikroTik gateway')
            ->assertSee('Test MikroTik connection')
            ->assertSee('Scan for APs')
            ->assertSee('Confirm at least one AP')
            ->assertSee('Build your first AP chain')
            ->assertSee('Run your first fault check');
    }

    public function test_new_account_has_zero_of_seven_progress(): void
    {
        [$user, $account] = $this->createUserAndAccount();

        $progress = app(OnboardingService::class)->accountSetupProgress($account);

        $this->assertSame(0, $progress['completed']);
        $this->assertSame(7, $progress['total']);
        $this->assertSame(0, $progress['percentage']);
        $this->assertSame('Create your first site', $progress['next_action']['label']);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Setup Progress: 0/7 complete');
    }

    public function test_account_with_site_mikrotik_ap_chain_and_fault_has_higher_progress(): void
    {
        [$user, $account] = $this->createUserAndAccount();
        [$site, $mikrotik, $scanResult, $accessPoint, $chain] = $this->createCompletedSetup($account);
        $this->createFaultDetection($account, $site, $mikrotik, $scanResult, $accessPoint, $chain);

        $progress = app(OnboardingService::class)->accountSetupProgress($account);

        $this->assertSame(7, $progress['completed']);
        $this->assertSame(100, $progress['percentage']);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Setup Progress: 7/7 complete')
            ->assertSee('100%');
    }

    public function test_next_recommended_action_changes_based_on_setup_state(): void
    {
        [, $account] = $this->createUserAndAccount();
        $service = app(OnboardingService::class);

        $this->assertSame('Create your first site', $service->nextRecommendedAction($account)['label']);

        $site = $this->createSite($account);
        $this->assertSame('Add a MikroTik gateway', $service->nextRecommendedAction($account)['label']);

        $mikrotik = $this->createMikrotik($account, $site, 'pending');
        $this->assertSame('Test MikroTik connection', $service->nextRecommendedAction($account)['label']);

        $mikrotik->update(['status' => 'online', 'last_seen_at' => now()]);
        $this->assertSame('Scan for APs', $service->nextRecommendedAction($account)['label']);
    }

    public function test_owner_and_admin_can_open_guided_setup_but_viewer_cannot(): void
    {
        [$owner, $account] = $this->createUserAndAccount();
        $admin = User::factory()->create(['account_id' => $account->id, 'role' => 'admin', 'email_verified_at' => now()]);
        $viewer = User::factory()->create(['account_id' => $account->id, 'role' => 'viewer', 'email_verified_at' => now()]);

        $this->actingAs($owner)->get(route('setup.index'))->assertOk()->assertSee('Build your first monitored network');
        $this->actingAs($admin)->get(route('setup.index'))->assertOk()->assertSee('Step 7');
        $this->actingAs($viewer)->get(route('setup.index'))->assertForbidden();
    }

    public function test_setup_progress_is_account_scoped_and_dashboard_guides_incomplete_accounts(): void
    {
        [$owner, $account] = $this->createUserAndAccount();
        [, $otherAccount] = $this->createUserAndAccount('OtherCo');
        [$site, $mikrotik, $scan, $accessPoint, $chain] = $this->createCompletedSetup($otherAccount);
        $this->createFaultDetection($otherAccount, $site, $mikrotik, $scan, $accessPoint, $chain);

        $progress = app(OnboardingService::class)->accountSetupProgress($account);

        $this->assertSame(0, $progress['completed']);
        $this->assertFalse($progress['is_complete']);
        $this->assertFalse($progress['status']['has_site']);

        $this->actingAs($owner)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Open guided setup');
    }

    public function test_completed_account_sees_completed_setup_actions(): void
    {
        [$owner, $account] = $this->createUserAndAccount();
        [$site, $mikrotik, $scan, $accessPoint, $chain] = $this->createCompletedSetup($account);
        $this->createFaultDetection($account, $site, $mikrotik, $scan, $accessPoint, $chain);

        $this->actingAs($owner)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Network is set up')
            ->assertSee('Scanner readiness');
    }

    private function createUserAndAccount(string $companyName = 'TestCo'): array
    {
        $account = Account::create([
            'company_name' => $companyName,
            'status' => 'trial',
        ]);

        $user = User::factory()->create([
            'account_id' => $account->id,
            'role' => 'owner',
            'email_verified_at' => now(),
        ]);

        return [$user, $account];
    }

    private function createCompletedSetup(Account $account): array
    {
        $site = $this->createSite($account);
        $mikrotik = $this->createMikrotik($account, $site, 'online');

        $scanResult = ScanResult::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $mikrotik->id,
            'scan_type' => 'free_scan',
            'scan_status' => 'success',
            'started_at' => now(),
            'finished_at' => now(),
            'duration_ms' => 100,
        ]);

        $accessPoint = AccessPoint::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $mikrotik->id,
            'name' => 'Main AP',
            'mac_address' => 'AA:BB:CC:00:00:01',
            'vendor' => 'TP-Link',
            'status' => 'online',
            'confirmed' => true,
            'manually_added' => false,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $chain = Chain::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $mikrotik->id,
            'name' => 'Main Chain',
            'status' => 'active',
            'sort_order' => 1,
        ]);

        return [$site, $mikrotik, $scanResult, $accessPoint, $chain];
    }

    private function createSite(Account $account): Site
    {
        return Site::create([
            'account_id' => $account->id,
            'name' => 'Main Site',
            'status' => 'active',
        ]);
    }

    private function createMikrotik(Account $account, Site $site, string $status): MikrotikDevice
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
            'status' => $status,
            'last_seen_at' => $status === 'online' ? now() : null,
        ]);
    }

    private function createFaultDetection(
        Account $account,
        Site $site,
        MikrotikDevice $mikrotik,
        ScanResult $scanResult,
        AccessPoint $accessPoint,
        Chain $chain
    ): FaultDetection {
        return FaultDetection::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $mikrotik->id,
            'scan_result_id' => $scanResult->id,
            'chain_id' => $chain->id,
            'fault_type' => 'single_ap_missing',
            'severity' => 'warning',
            'last_working_ap_id' => null,
            'first_missing_ap_id' => $accessPoint->id,
            'affected_ap_ids_json' => [$accessPoint->id],
            'suggested_action' => 'Check power at the AP.',
            'confidence_score' => 90,
            'status' => 'open',
        ]);
    }
}
