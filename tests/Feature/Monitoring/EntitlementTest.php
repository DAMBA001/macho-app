<?php

namespace Tests\Feature\Monitoring;

use App\Models\Account;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\AlertService;
use App\Services\MikrotikPullMonitoringService;
use App\Services\PlanLimitService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class EntitlementTest extends TestCase
{
    use BuildsNetwork, RefreshDatabase;

    protected bool $subscribeNewAccounts = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
    }

    public function test_accounts_without_a_subscription_have_no_access(): void
    {
        [$user, $account] = $this->owner();
        $limits = app(PlanLimitService::class);

        $this->assertFalse($limits->canCreateSite($account));
        $this->assertFalse($limits->canCreateMikrotik($account));
        $this->assertFalse($limits->canConfirmAp($account));
        $this->assertSame(0, $limits->limitSummary($account)['sites']['max']);

        $this->actingAs($user)->get(route('dashboard'))->assertForbidden()->assertSee('Subscription required');
        $this->post(route('sites.store'), ['name' => 'Nope'])->assertForbidden();
        $this->assertDatabaseCount('sites', 0);
        $this->get(route('billing.index'))->assertOk()->assertSee('This account has no subscription.');
        $this->get(route('profile.edit'))->assertOk();
    }

    public function test_trials_expire(): void
    {
        [$user, $account] = $this->owner();
        $this->subscribe($account, 'starter', ['status' => 'trial', 'starts_at' => now(), 'renews_at' => now()->addDays(30)]);

        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('Your trial ends');
        $this->get(route('billing.index'))->assertOk()->assertSee('Trial ends');

        $this->travel(31)->days();
        $this->get(route('dashboard'))->assertForbidden()->assertSee('Your trial has ended.');
    }

    public function test_undated_trials_and_ended_subscriptions_expire(): void
    {
        $limits = app(PlanLimitService::class);
        [, $trial] = $this->owner();
        $this->subscribe($trial, 'starter', ['status' => 'trial']);
        [, $ended] = $this->owner();
        $this->subscribe($ended, 'starter', ['ends_at' => now()->subMinute()]);
        [, $cancelled] = $this->owner();
        $this->subscribe($cancelled, 'starter', ['status' => 'cancelled']);
        [, $suspended] = $this->owner();
        $this->subscribe($suspended, 'starter');
        $suspended->update(['status' => 'suspended']);

        $this->assertTrue($limits->hasAccess($trial));
        $this->assertFalse($limits->hasAccess($ended));
        $this->assertFalse($limits->hasAccess($cancelled));
        $this->assertFalse($limits->hasAccess($suspended));

        $this->travel(31)->days();
        $this->assertFalse($limits->hasAccess($trial));
    }

    public function test_registration_always_starts_a_dated_trial(): void
    {
        Plan::query()->delete();

        $this->post('/register', [
            'name' => 'New Owner',
            'company_name' => 'New ISP',
            'email' => 'new@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $subscription = Subscription::query()->sole();
        $this->assertSame('trial', $subscription->status);
        $this->assertNotNull($subscription->ends_at);
        $this->assertTrue(app(PlanLimitService::class)->hasAccess(Account::query()->sole()));
    }

    public function test_starter_plan_cannot_use_gated_features(): void
    {
        [$user, $account] = $this->owner();
        $this->subscribe($account, 'starter');
        [$site, $device] = $this->network($account);
        $this->actingAs($user);

        $this->get(route('reports.index'))->assertForbidden()->assertSee('Reports are not included');
        $this->get(route('reports.scans.csv'))->assertForbidden();
        $this->get(route('alerts.index'))->assertForbidden();
        $this->get(route('notification-settings.index'))->assertForbidden();
        $this->get(route('sites.show', $site))->assertOk()->assertSee('Upgrade to enable push monitoring');

        $this->patch(route('mikrotik-devices.push-monitoring.update', [$site, $device]), ['push_action' => 'enable'])->assertSessionHas('error');
        $this->patch(route('mikrotik-devices.pull-monitoring.update', [$site, $device]), ['pull_action' => 'enable'])->assertSessionHas('error');
        $this->patch(route('sites.fault-notification-rule.update', $site), ['enabled' => 1, 'min_severity' => 'low', 'cooldown_minutes' => 5])->assertSessionHas('error');

        $event = app(AlertService::class)->createAlert($account->id, $site->id, 'test', 'warning', 'T', 'M');
        $this->assertFalse((bool) $event->is_alert);

        $device->update(['pull_monitoring_enabled' => true, 'push_enabled' => true, 'push_token_hash' => Hash::make('token')]);
        $this->assertSame('skipped', app(MikrotikPullMonitoringService::class)->runDevice($device)['status']);
        $this->assertFalse($device->fresh()->pull_monitoring_enabled);
        $this->postJson(route('api.mikrotik.snapshots.store', $device), ['identity' => 'gw'], ['Authorization' => 'Bearer token'])
            ->assertForbidden();
        $this->assertDatabaseCount('mikrotik_push_snapshots', 0);
    }

    public function test_growth_plan_gets_alerts_but_not_reports(): void
    {
        [$user, $account] = $this->owner();
        $this->subscribe($account, 'growth');

        $this->actingAs($user)->get(route('alerts.index'))->assertOk();
        $this->get(route('reports.index'))->assertForbidden();
    }

    private function subscribe(Account $account, string $slug, array $attributes = []): Subscription
    {
        return Subscription::create($attributes + [
            'account_id' => $account->id,
            'plan_id' => Plan::where('slug', $slug)->value('id'),
            'status' => 'active',
        ]);
    }
}
