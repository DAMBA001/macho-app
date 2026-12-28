<?php

namespace Tests\Feature\Reporting;

use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardFiguresTest extends TestCase
{
    use CreatesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReports();
    }

    private function figures(User $user): array
    {
        return array_map(fn (array $figure) => $figure['value'], $this->actingAs($user)->getJson(route('analytics.dashboard'))->assertOk()->json('figures'));
    }

    public function test_figures_count_revenue_and_subscribers(): void
    {
        $this->sale(10000, at: $this->kampala('2026-12-15 00:00:00'));
        $this->sale(20000, at: $this->kampala('2026-12-14 23:59:59'));
        $this->sale(40000, at: $this->kampala('2026-11-30 23:59:59'));
        $this->sale(80000, ['currency' => 'USD']);
        $this->reverse($this->sale(5000));

        $active = $this->subscriber();
        $this->subscriber(['expires_at' => now()->addDays(3)]);
        $this->subscriber(['expires_at' => null]);
        $this->subscriber(['expires_at' => now()->subHour(), 'grace_until' => now()->addDay()]);
        $this->subscriber(['expires_at' => now()->subHour()]);
        $this->subscriber(['status' => 'paused', 'expires_at' => now()->addDay()]);
        $this->subscriber()->delete();

        $router = $this->router();
        $this->online($router, $active);
        $this->online($router, $active);
        $this->online($router, null);
        $this->online($router, $this->subscriber(['status' => 'blocked']), ['stopped_at' => now()->format('Y-m-d H:i:s')]);

        $this->assertSame([
            'revenue_today' => 10000,
            'revenue_month' => 30000,
            'active_subscribers' => 4,
            'online_subscribers' => 1,
            'expiring_subscribers' => 1,
        ], $this->figures($this->owner));

        $this->get(route('dashboard'))->assertOk()
            ->assertSee('data-reporting-dashboard', false)
            ->assertSee('UGX 10,000')
            ->assertSee('UGX 30,000')
            ->assertSee('Expiring soon');
    }

    public function test_each_figure_needs_its_permission(): void
    {
        $this->sale(12345);

        $finance = $this->member('finance');
        $this->assertSame(['revenue_today', 'revenue_month', 'active_subscribers', 'expiring_subscribers'], array_keys($this->figures($finance)));
        $this->get(route('dashboard'))->assertOk()->assertSee('UGX 12,345')->assertDontSee('Online subscribers');

        $support = $this->member('support');
        $this->assertSame(['active_subscribers', 'online_subscribers', 'expiring_subscribers'], array_keys($this->figures($support)));
        $this->get(route('dashboard'))->assertOk()->assertSee('Online subscribers')->assertDontSee('UGX 12,345')->assertDontSee('Revenue today');

        $sales = $this->member('sales');
        $this->assertSame(['active_subscribers', 'expiring_subscribers'], array_keys($this->figures($sales)));

        $unknown = $this->member('unknown');
        $this->actingAs($unknown)->getJson(route('analytics.dashboard'))->assertForbidden();
    }

    public function test_users_without_an_account_see_nothing(): void
    {
        app(TenantContext::class)->set(null);
        $user = User::factory()->create(['role' => 'owner']);
        $this->actingAs($user);

        $this->assertSame('', trim(view('reporting.partials.dashboard')->render()));
        $this->getJson(route('analytics.dashboard'))->assertForbidden();
        $this->get(route('analytics.index'))->assertForbidden();
    }

    public function test_figures_stay_within_the_account(): void
    {
        $other = $this->makeAccount('Other');
        $this->sale(99000, account: $other);
        $subscriber = $this->subscriber(['expires_at' => now()->addDay()], $other);
        $this->online($this->router(account: $other), $subscriber);

        app(TenantContext::class)->set(null);

        $this->assertSame([0, 0, 0, 0, 0], array_values($this->figures($this->owner)));
        $this->get(route('dashboard'))->assertOk()->assertDontSee('UGX 99,000');
    }
}
