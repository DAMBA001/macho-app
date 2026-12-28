<?php

namespace Tests\Feature\Workspace;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ConsoleNavigationTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    private const MODULES = [
        'subscribers.index' => 'subscribers',
        'packages.index' => 'packages',
        'routers.index' => 'routers',
        'sessions.index' => 'sessions',
        'payments.index' => 'payments',
        'messages.index' => 'messages',
        'invoices.index' => 'invoices',
        'vouchers.index' => 'vouchers',
        'hotspot.index' => 'hotspot',
        'tickets.index' => 'tickets',
        'leads.index' => 'leads',
        'expenses.index' => 'expenses',
        'equipment.index' => 'equipment',
        'portal-settings.index' => 'customer-portal',
        'analytics.index' => 'analytics',
        'exports.index' => 'exports',
        'audit.index' => 'audit',
        'developer.index' => 'developer',
        'getting-started.index' => 'getting-started',
    ];

    public function test_owner_sees_every_monitoring_link(): void
    {
        $response = $this->actingAs($this->staff($this->workspace()))->get(route('profile.edit'))->assertOk();

        foreach (['dashboard', 'sites.index', 'access-points.index', 'chains.index', 'scans.index', 'faults.index',
            'activity.index', 'alerts.index', 'reports.index', 'scanner-readiness.index', 'team.index',
            'billing.index', 'workspace.settings', 'profile.edit'] as $route) {
            $response->assertSee('href="'.route($route).'"', false);
        }

        $response->assertSee('action="'.route('logout').'"', false);
        $response->assertSee('id="console-sidebar"', false);
    }

    public function test_monitoring_links_keep_their_permissions(): void
    {
        $account = $this->workspace();

        $this->actingAs($this->staff($account, 'viewer'))->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('href="'.route('sites.index').'"', false)
            ->assertDontSee('href="'.route('scanner-readiness.index').'"', false)
            ->assertDontSee('href="'.route('team.index').'"', false)
            ->assertDontSee('href="'.route('billing.index').'"', false)
            ->assertDontSee('href="'.route('workspace.settings').'"', false);

        $this->actingAs($this->staff($account, 'admin'))->get(route('profile.edit'))
            ->assertSee('href="'.route('workspace.settings').'"', false)
            ->assertSee('href="'.route('team.index').'"', false)
            ->assertDontSee('href="'.route('billing.index').'"', false);
    }

    public function test_module_links_need_a_route_and_the_permission(): void
    {
        $account = $this->workspace();
        $owner = $this->staff($account);

        $this->removeModuleRoutes();
        $this->actingAs($owner)->get(route('profile.edit'))
            ->assertOk()
            ->assertDontSee('>Packages<', false)
            ->assertDontSee('>Subscribers<', false);

        $this->addModuleRoutes();
        $this->actingAs($owner)->get(route('profile.edit'))
            ->assertSee('href="'.route('packages.index').'"', false)
            ->assertSee('href="'.route('subscribers.index').'"', false)
            ->assertSee('href="'.route('routers.index').'"', false);

        $this->actingAs($this->staff($account, 'sales'))->get(route('profile.edit'))
            ->assertSee('href="'.route('packages.index').'"', false)
            ->assertSee('href="'.route('subscribers.index').'"', false)
            ->assertDontSee('href="'.route('routers.index').'"', false);
    }

    public function test_limited_dashboard_links_to_available_modules(): void
    {
        $this->removeModuleRoutes();
        $this->addModuleRoutes();

        $response = $this->actingAs($this->staff($this->workspace(), 'finance'))->get(route('dashboard'))->assertOk();

        $html = $response->getContent();
        $start = strpos($html, 'data-dashboard-modules');
        $this->assertNotFalse($start);
        $modules = substr($html, $start);

        $this->assertStringContainsString(route('packages.index'), $modules);
        $this->assertStringContainsString(route('subscribers.index'), $modules);
        $this->assertStringNotContainsString(route('routers.index'), $html);
        $this->assertStringNotContainsString(route('workspace.settings'), $html);
    }

    public function test_limited_dashboard_explains_when_no_modules_exist(): void
    {
        $this->removeModuleRoutes();

        $this->actingAs($this->staff($this->workspace(), 'sales'))->get(route('dashboard'))
            ->assertOk()
            ->assertSee('No modules are available for your role yet.');
    }

    public function test_shell_shows_only_the_current_workspace_brand(): void
    {
        $mine = $this->workspace('Mine ISP', ['brand_name' => 'Mine Brand', 'brand_color' => '#123456']);
        $this->workspace('Rival ISP', ['brand_color' => '#654321']);

        $this->actingAs($this->staff($mine, 'support'))->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Mine Brand')
            ->assertSee('--brand: #123456', false)
            ->assertDontSee('Rival ISP')
            ->assertDontSee('#654321');
    }

    public function test_unsafe_stored_colours_are_ignored(): void
    {
        $account = $this->workspace('Mine', ['brand_color' => 'red;x']);

        $this->actingAs($this->staff($account))->get(route('profile.edit'))
            ->assertOk()
            ->assertDontSee('--brand:', false);
    }

    public function test_shell_renders_for_a_user_without_a_workspace(): void
    {
        $this->actingAs(User::factory()->create())->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('MACHO APP')
            ->assertDontSee('href="'.route('workspace.settings').'"', false);
    }

    private function addModuleRoutes(): void
    {
        foreach (self::MODULES as $name => $uri) {
            Route::get($uri, fn () => 'ok')->name($name);
        }

        Route::getRoutes()->refreshNameLookups();
    }

    private function removeModuleRoutes(): void
    {
        $routes = new RouteCollection;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! array_key_exists((string) $route->getName(), self::MODULES)) {
                $routes->add($route);
            }
        }

        app('router')->setRoutes($routes);
    }
}
