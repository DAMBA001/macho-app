<?php

namespace Tests\Feature\Reporting;

use App\Models\Expense;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use CreatesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReports();
    }

    private function page(array $range = [])
    {
        return $this->actingAs($this->owner)->get(route('analytics.index', $range))->assertOk();
    }

    private function totals(array $rows, string $key = 'name'): array
    {
        return array_column(array_map(fn (array $row) => [$key => $row[$key], 'total' => $row['total']->minor], $rows), 'total', $key);
    }

    public function test_an_empty_workspace_renders(): void
    {
        $response = $this->page();
        $this->assertSame(30, $response->viewData('period')->days());
        $this->assertSame('2026-12-15', $response->viewData('period')->to->toDateString());
        $response->assertSee('No package sales')->assertSee('data-chart="revenue"', false)->assertSee('data-chart="subscribers"', false);
    }

    public function test_charts_follow_the_workspace_timezone(): void
    {
        $this->sale(1000, at: $this->kampala('2026-12-09 23:59:59'));
        $this->sale(2000, at: $this->kampala('2026-12-10 00:00:00'));
        $this->reverse($this->sale(500, at: $this->kampala('2026-12-10 10:00:00')), $this->kampala('2026-12-11 08:00:00'));
        $this->sale(4000, at: $this->kampala('2026-12-12 00:00:00'));
        $this->subscriber(['created_at' => $this->kampala('2026-12-10 01:00:00')]);
        $this->subscriber(['created_at' => $this->kampala('2026-12-11 23:00:00')]);

        $response = $this->page(['from' => '2026-12-10', 'to' => '2026-12-11']);

        $this->assertSame([['label' => '10 Dec', 'value' => 2500], ['label' => '11 Dec', 'value' => -500]], $response->viewData('revenueSeries'));
        $this->assertSame([1, 1], array_column($response->viewData('subscriberSeries'), 'value'));
        $summary = $response->viewData('summary');
        $this->assertSame(2000, $summary['revenue']->minor);
        $this->assertSame(2, $summary['payments']);
        $this->assertSame(1, $summary['reversals']);
        $this->assertSame(2, $response->viewData('newSubscribers'));
    }

    public function test_longer_ranges_group_by_week_and_month(): void
    {
        $this->sale(1000, at: $this->kampala('2026-11-20 10:00:00'));
        $this->sale(3000, at: $this->kampala('2026-12-01 10:00:00'));

        $weekly = $this->page(['from' => '2026-10-01', 'to' => '2026-12-15']);
        $this->assertSame('week', $weekly->viewData('period')->granularity());
        $this->assertSame(4000, array_sum(array_column($weekly->viewData('revenueSeries'), 'value')));

        $monthly = $this->page(['from' => '2026-01-01', 'to' => '2026-12-15']);
        $series = array_column($monthly->viewData('revenueSeries'), 'value', 'label');
        $this->assertCount(12, $series);
        $this->assertSame(1000, $series['Nov 2026']);
        $this->assertSame(3000, $series['Dec 2026']);
    }

    public function test_invalid_ranges_fall_back_to_the_default(): void
    {
        foreach ([['from' => '2026-12-10', 'to' => '2026-12-01'], ['from' => '2024-01-01', 'to' => '2026-12-01'], ['from' => 'yesterday'], ['to' => ['x']]] as $range) {
            $response = $this->page($range);
            $this->assertNotNull($response->viewData('rangeError'));
            $this->assertSame(30, $response->viewData('period')->days());
        }
    }

    public function test_packages_methods_and_routers(): void
    {
        $home = $this->package('Home');
        $old = $this->package('Legacy');
        $router = $this->router('Tower');

        $this->sale(5000, ['package_id' => $home->id, 'mikrotik_device_id' => $router->id, 'method' => 'mobile_money']);
        $this->sale(2000, ['package_id' => $home->id, 'mikrotik_device_id' => $router->id]);
        $this->sale(9000, ['package_id' => $old->id, 'method' => 'bank']);
        $invoice = Invoice::factory()->create(['package_id' => $home->id]);
        $this->sale(500, ['invoice_id' => $invoice->id, 'purpose' => 'invoice']);
        $this->reverse($this->sale(1000, ['package_id' => $home->id]));
        $old->delete();

        $response = $this->page();
        $packages = $response->viewData('packages');

        $this->assertSame(['Legacy' => 9000, 'Home' => 7500], $this->totals($packages));
        $this->assertTrue($packages[0]['archived']);
        $response->assertSee('Legacy')->assertSee('(archived)');
        $this->assertSame(['Bank transfer' => 9000, 'Mobile money' => 5000, 'Cash' => 2500], $this->totals($response->viewData('methods'), 'label'));
        $this->assertSame(['No router' => 9500, 'Tower' => 7000], $this->totals($response->viewData('routers')));
    }

    public function test_profit_and_loss_attributes_revenue_to_sites(): void
    {
        $north = $this->site('North');
        $south = $this->site('South');
        $router = $this->router('South router', $south);

        $this->sale(10000, ['subscriber_id' => $this->subscriber(['site_id' => $north->id])->id, 'mikrotik_device_id' => $router->id]);
        $this->sale(6000, ['subscriber_id' => $this->subscriber()->id, 'mikrotik_device_id' => $router->id]);
        $this->sale(1000, ['mikrotik_device_id' => $router->id]);
        $deleted = $this->subscriber(['site_id' => $north->id]);
        $this->sale(2000, ['subscriber_id' => $deleted->id]);
        $deleted->delete();
        $this->sale(3000);
        LedgerEntry::query()->create(['type' => 'adjustment', 'amount_minor' => 500, 'currency' => 'UGX', 'idempotency_key' => 'adj', 'occurred_at' => now()]);

        Expense::factory()->create(['site_id' => $north->id, 'amount_minor' => 4000]);
        Expense::factory()->create(['site_id' => $south->id, 'amount_minor' => 8000]);
        Expense::factory()->create(['site_id' => null, 'amount_minor' => 1000]);
        Expense::factory()->create(['site_id' => $north->id, 'amount_minor' => 99999, 'incurred_at' => now()->subYear()]);

        $report = $this->page()->viewData('profitAndLoss');
        $rows = array_map(fn (array $row) => [$row['name'], $row['revenue']->minor, $row['expenses']->minor, $row['profit']->minor], $report['rows']);

        $this->assertSame([
            ['North', 12000, 4000, 8000],
            ['South', 7000, 8000, -1000],
            ['Unassigned', 3500, 1000, 2500],
        ], $rows);
        $this->assertSame(9500, $report['profit']->minor);
    }

    public function test_access_needs_reports_view(): void
    {
        foreach (['support', 'sales', 'technician', 'viewer'] as $role) {
            $this->actingAs($this->member($role))->get(route('analytics.index'))->assertForbidden();
        }

        $this->actingAs($this->member('finance'))->get(route('analytics.index'))->assertOk();
    }

    public function test_sections_follow_their_permissions(): void
    {
        $this->sale(7777);

        Gate::define('expenses.view', fn () => false);
        $this->page()->assertSee('UGX 7,777')->assertDontSee('Profit and loss per site');

        Gate::define('expenses.view', fn () => true);
        Gate::define('revenue.view', fn () => false);
        $this->page()
            ->assertDontSee('UGX 7,777')
            ->assertDontSee('data-chart="revenue"', false)
            ->assertDontSee('Top packages')
            ->assertDontSee('Payments per router')
            ->assertDontSee('Profit and loss per site')
            ->assertDontSee('Daily sales email')
            ->assertSee('data-chart="subscribers"', false);

        Gate::define('subscribers.view', fn () => false);
        $this->page()->assertSee('No reports available');
    }

    public function test_reports_stay_within_the_account(): void
    {
        $other = $this->makeAccount('Other');
        $site = $this->site('Foreign site', $other);
        $this->sale(55000, [
            'package_id' => $this->package('Foreign package', $other)->id,
            'mikrotik_device_id' => $this->router('Foreign router', $site, $other)->id,
            'subscriber_id' => $this->subscriber(['site_id' => $site->id], $other)->id,
        ], account: $other);
        $this->as($other, fn () => Expense::factory()->create(['site_id' => $site->id]));

        app(TenantContext::class)->set(null);
        $response = $this->page();

        $this->assertSame(0, $response->viewData('summary')['revenue']->minor);
        $this->assertSame(0, $response->viewData('newSubscribers'));
        $this->assertSame([], $response->viewData('packages'));
        $this->assertSame([], $response->viewData('profitAndLoss')['rows']);
        $response->assertDontSee('Foreign');
    }
}
