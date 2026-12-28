<?php

namespace Tests\Feature;

use App\Models\AccessPoint;
use App\Models\Account;
use App\Models\DetectedDevice;
use App\Models\MikrotikDevice;
use App\Models\Plan;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class PlanLimitsTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_site_limit_blocks_extra_sites(): void
    {
        [$user, $account] = $this->createSubscribedUser(['max_sites' => 1]);
        $this->createSite($account, 'Existing Site');

        $response = $this->actingAs($user)->post(route('sites.store'), [
            'name' => 'Blocked Site',
            'location' => 'Kampala',
            'description' => null,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');

        $this->assertDatabaseMissing('sites', [
            'account_id' => $account->id,
            'name' => 'Blocked Site',
        ]);
    }

    public function test_mikrotik_limit_blocks_extra_mikrotiks(): void
    {
        [$user, $account] = $this->createSubscribedUser(['max_mikrotiks' => 1]);
        $site = $this->createSite($account);
        $this->createMikrotik($account, $site, 'Existing MikroTik');

        $response = $this->actingAs($user)->post(route('mikrotik-devices.store', $site), [
            'name' => 'Blocked MikroTik',
            'host' => '192.168.88.2',
            'ssh_port' => 22,
            'username' => 'admin',
            'password' => null,
            'connection_type' => 'ssh',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');

        $this->assertDatabaseMissing('mikrotik_devices', [
            'account_id' => $account->id,
            'name' => 'Blocked MikroTik',
        ]);
    }

    public function test_ap_limit_blocks_extra_confirmations(): void
    {
        [$user, $account] = $this->createSubscribedUser(['max_aps' => 1]);
        $site = $this->createSite($account);
        $mikrotik = $this->createMikrotik($account, $site);
        $this->createAccessPoint($account, $site, $mikrotik, 'AA:BB:CC:00:00:01');
        $detectedDevice = $this->createDetectedDevice($account, $site, $mikrotik, 'AA:BB:CC:00:00:02');

        $response = $this->actingAs($user)->post(route('detected-devices.confirm-ap', $detectedDevice), [
            'name' => 'Blocked AP',
            'location' => 'Pole 2',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');

        $this->assertDatabaseMissing('access_points', [
            'account_id' => $account->id,
            'mac_address' => 'AA:BB:CC:00:00:02',
        ]);
    }

    public function test_billing_page_loads(): void
    {
        [$user] = $this->createSubscribedUser();
        $this->createPublicPlans();

        $this->actingAs($user)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertSee('Current plan')
            ->assertSee('Subscription: Active')
            ->assertSee('Payments not connected yet')
            ->assertSee('Starter')
            ->assertSee('Growth ISP')
            ->assertSee('Pro ISP')
            ->assertSee('Upgrade coming soon')
            ->assertSee('One safe free scan per MikroTik fingerprint');
    }

    public function test_billing_usage_is_account_scoped(): void
    {
        [$user, $account] = $this->createSubscribedUser([
            'name' => 'Current Usage Plan',
            'slug' => 'current_usage_plan',
            'max_sites' => 3,
            'max_mikrotiks' => 3,
            'max_aps' => 3,
        ]);
        [, $otherAccount] = $this->createSubscribedUser([
            'name' => 'Other Plan',
            'slug' => 'other_plan',
            'max_sites' => 10,
            'max_mikrotiks' => 10,
            'max_aps' => 10,
        ], 'OtherCo');
        $this->createPublicPlans();

        $site = $this->createSite($account);
        $mikrotik = $this->createMikrotik($account, $site);
        $this->createAccessPoint($account, $site, $mikrotik, 'AA:BB:CC:00:00:03');

        $otherSite = $this->createSite($otherAccount, 'Other Site');
        $otherMikrotik = $this->createMikrotik($otherAccount, $otherSite, 'Other MikroTik');
        $this->createAccessPoint($otherAccount, $otherSite, $otherMikrotik, 'AA:BB:CC:00:00:04');

        $this->actingAs($user)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertSee('1 / 3')
            ->assertDontSee('2 / 3');
    }

    public function test_billing_shows_near_limit_upgrade_reason_for_current_account(): void
    {
        [$user, $account] = $this->createSubscribedUser([
            'name' => 'Starter',
            'slug' => 'starter',
            'max_sites' => 1,
            'max_mikrotiks' => 1,
            'max_aps' => 20,
        ]);
        $this->createPublicPlans();
        $this->createSite($account);

        $this->actingAs($user)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertSee('You have reached the sites limit for this plan.')
            ->assertSee('Growth ISP is the next step');
    }

    public function test_billing_does_not_require_fake_payment_route(): void
    {
        $this->assertFalse(Route::has('billing.checkout'));
        $this->assertFalse(Route::has('billing.payment'));
        $this->assertFalse(Route::has('payments.checkout'));
    }

    private function createSubscribedUser(array $planOverrides = [], string $companyName = 'TestCo'): array
    {
        $account = Account::create([
            'company_name' => $companyName,
            'status' => 'trial',
        ]);

        $user = User::factory()->create([
            'account_id' => $account->id,
            'email_verified_at' => now(),
        ]);

        $plan = Plan::create(array_merge([
            'name' => $companyName . ' Plan',
            'slug' => strtolower($companyName) . '_plan_' . uniqid(),
            'monthly_price' => 50000,
            'currency' => 'UGX',
            'max_sites' => 5,
            'max_mikrotiks' => 5,
            'max_aps' => 5,
            'supports_continuous_monitoring' => false,
            'supports_alerts' => false,
            'supports_reports' => false,
            'is_active' => true,
        ], $planOverrides));

        Subscription::create([
            'account_id' => $account->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now(),
            'renews_at' => now()->addMonth(),
        ]);

        return [$user, $account, $plan];
    }

    private function createPublicPlans(): void
    {
        foreach ([
            ['name' => 'Starter', 'slug' => 'starter', 'monthly_price' => 50000, 'max_sites' => 1, 'max_mikrotiks' => 1, 'max_aps' => 20],
            ['name' => 'Growth ISP', 'slug' => 'growth', 'monthly_price' => 120000, 'max_sites' => 3, 'max_mikrotiks' => 3, 'max_aps' => 50, 'supports_continuous_monitoring' => true, 'supports_alerts' => true],
            ['name' => 'Pro ISP', 'slug' => 'pro_isp', 'monthly_price' => 300000, 'max_sites' => 10, 'max_mikrotiks' => 5, 'max_aps' => 200, 'supports_continuous_monitoring' => true, 'supports_alerts' => true, 'supports_reports' => true],
        ] as $planData) {
            Plan::updateOrCreate(
                ['slug' => $planData['slug']],
                array_merge([
                    'currency' => 'UGX',
                    'supports_continuous_monitoring' => false,
                    'supports_alerts' => false,
                    'supports_reports' => false,
                    'is_active' => true,
                ], $planData)
            );
        }
    }

    private function createSite(Account $account, string $name = 'Main Site'): Site
    {
        return Site::create([
            'account_id' => $account->id,
            'name' => $name,
            'status' => 'active',
        ]);
    }

    private function createMikrotik(Account $account, Site $site, string $name = 'Main MikroTik'): MikrotikDevice
    {
        return MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => $name,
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
            'name' => 'AP ' . $macAddress,
            'mac_address' => $macAddress,
            'vendor' => 'TP-Link',
            'status' => 'online',
            'confirmed' => true,
            'manually_added' => false,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    private function createDetectedDevice(Account $account, Site $site, MikrotikDevice $mikrotik, string $macAddress): DetectedDevice
    {
        $scanResult = ScanResult::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $mikrotik->id,
            'scan_type' => 'free_scan',
            'scan_status' => 'success',
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        return DetectedDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $mikrotik->id,
            'scan_result_id' => $scanResult->id,
            'mac_address' => $macAddress,
            'vendor' => 'TP-Link',
            'source_bridge' => true,
            'source_dhcp' => false,
            'source_arp' => false,
            'confidence_score' => 90,
            'device_category' => 'likely_ap',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'ignored' => false,
        ]);
    }
}
