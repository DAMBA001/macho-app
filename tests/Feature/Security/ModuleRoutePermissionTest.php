<?php

namespace Tests\Feature\Security;

use App\Contracts\AuditLogger;
use App\Enums\Permission;
use App\Http\Middleware\Foundation\RequireMonitoringAccess;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Reporting\DashboardFigures;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;
use Tests\TestCase;

class ModuleRoutePermissionTest extends TestCase
{
    use RefreshDatabase;

    /** Module routes that check access themselves. */
    private const ALLOWED = ['search.index', 'platform.*'];

    /** Gates built from several permissions. */
    private const COMBINED_GATES = [DashboardFigures::GATE];

    public function test_every_module_route_has_permission_middleware(): void
    {
        $routes = $this->moduleRoutes();
        $this->assertGreaterThan(100, count($routes));

        $missing = [];

        foreach ($routes as $route) {
            $name = (string) $route->getName();

            if ($name !== '' && Str::is(self::ALLOWED, $name)) {
                continue;
            }

            $permissions = $this->permissions($route);

            if ($permissions === []) {
                $missing[] = implode('|', $route->methods()).' /'.$route->uri().' ('.$name.')';

                continue;
            }

            foreach ($permissions as $permission) {
                $this->assertTrue(
                    Permission::tryFrom($permission) !== null || in_array($permission, self::COMBINED_GATES, true),
                    "{$name} uses the unknown permission {$permission}.",
                );
            }
        }

        $this->assertSame([], $missing, 'Module routes without permission middleware: '.implode(', ', $missing));
    }

    public function test_module_routes_require_a_signed_in_verified_user(): void
    {
        foreach ($this->moduleRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth', $middleware, $route->uri());
            $this->assertContains('verified', $middleware, $route->uri());
        }
    }

    public function test_audit_pages_open_without_asking_for_a_password(): void
    {
        $account = Account::query()->create(['company_name' => 'Audit ISP', 'status' => 'trial']);
        $owner = User::factory()->create(['account_id' => $account->id, 'role' => 'owner']);

        app(TenantContext::class)->set($account);
        app(AuditLogger::class)->record('workspace.updated', $account);
        $entry = AuditLog::query()->where('action', 'workspace.updated')->sole();
        app(TenantContext::class)->set(null);

        $this->actingAs($owner)->withoutPasswordConfirmation();

        $this->get('/audit')->assertOk()->assertDontSee('type="password"', false);
        $this->get(route('audit.show', $entry->id))->assertOk()->assertDontSee('type="password"', false);
    }

    /** @return list<Route> */
    private function moduleRoutes(): array
    {
        $registered = $this->app['router'];
        $probe = new Router($this->app['events'], $this->app);
        RouteFacade::swap($probe);

        try {
            foreach (glob(base_path('routes/modules/*.php')) as $file) {
                require $file;
            }
        } finally {
            RouteFacade::swap($registered);
        }

        $routes = [];

        foreach ($probe->getRoutes() as $declared) {
            $method = $declared->methods()[0];
            $route = collect($registered->getRoutes()->getRoutes())
                ->first(fn (Route $candidate) => $candidate->uri() === $declared->uri() && in_array($method, $candidate->methods(), true));

            $this->assertNotNull($route, "Module route /{$declared->uri()} is not registered.");
            $this->assertNotContains(RequireMonitoringAccess::class, $route->gatherMiddleware());
            $routes[] = $route;
        }

        return $routes;
    }

    /** @return list<string> */
    private function permissions(Route $route): array
    {
        $permissions = [];

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'can:')) {
                $permissions[] = explode(',', substr($middleware, 4))[0];
            }
        }

        return $permissions;
    }
}
