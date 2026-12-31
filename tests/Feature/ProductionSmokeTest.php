<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Site;
use App\Models\User;
use App\Services\DeploymentReadinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class ProductionSmokeTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_health_endpoint_returns_safe_json(): void
    {
        config([
            'app.key' => 'base64:YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE=',
            'database.connections.sqlite.password' => 'do-not-render-db-password',
        ]);

        $this->get('/health')
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'status' => 'ok',
                'app' => config('app.name'),
            ])
            ->assertJsonStructure([
                'ok',
                'status',
                'app',
                'timestamp',
            ])
            ->assertJsonMissingPath('environment')
            ->assertDontSee('YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE=', false)
            ->assertDontSee('do-not-render-db-password', false);
    }

    public function test_production_smoke_command_outputs_local_not_ready_without_secrets(): void
    {
        config([
            'app.url' => 'http://127.0.0.1:8080',
            'app.debug' => true,
            'database.connections.sqlite.password' => 'super-secret-db-password',
        ]);

        $exitCode = Artisan::call('macho:production-smoke-test');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Production smoke test: NOT READY', $output);
        $this->assertStringContainsString('Public HTTPS readiness not ready', $output);
        $this->assertStringContainsString('APP_DEBUG enabled', $output);
        $this->assertStringContainsString('Local production smoke test only', $output);
        $this->assertStringContainsString('no MikroTik gateway was contacted', $output);
        $this->assertStringNotContainsString('super-secret-db-password', $output);
        $this->assertStringNotContainsString('push_token_hash', $output);
        $this->assertStringNotContainsString('Running read-only field scan', $output);
    }

    public function test_production_smoke_json_outputs_structured_safe_payload(): void
    {
        config([
            'app.url' => 'http://127.0.0.1:8080',
            'app.debug' => true,
            'database.connections.sqlite.password' => 'json-secret-db-password',
        ]);

        $exitCode = Artisan::call('macho:production-smoke-test', [
            '--json' => true,
        ]);
        $output = Artisan::output();
        $payload = json_decode($output, true);

        $this->assertSame(1, $exitCode);
        $this->assertSame('not_ready', $payload['status'] ?? null);
        $this->assertSame(true, $payload['local_only'] ?? null);
        $this->assertSame('not_ready', $payload['deployment_readiness_status'] ?? null);
        $this->assertSame('pass', collect($payload['checks'] ?? [])->firstWhere('key', 'health_route')['status'] ?? null);
        $this->assertSame('pass', collect($payload['checks'] ?? [])->firstWhere('key', 'scanner_readiness_command')['status'] ?? null);
        $this->assertStringNotContainsString('json-secret-db-password', $output);
        $this->assertStringNotContainsString('push_token_hash', $output);
    }

    public function test_deployment_readiness_includes_vps_production_checks(): void
    {
        config([
            'app.url' => 'http://127.0.0.1:8080',
            'app.debug' => false,
        ]);

        $result = app(DeploymentReadinessService::class)->evaluate();
        $checks = collect($result['checks']);

        $this->assertSame('pass', $checks->firstWhere('key', 'health_route')['status'] ?? null);
        $this->assertSame('pass', $checks->firstWhere('key', 'queue_worker_requirement')['status'] ?? null);
        $this->assertSame('pass', $checks->firstWhere('key', 'scheduler_requirement')['status'] ?? null);
        $this->assertSame('pass', $checks->firstWhere('key', 'deployment_docs')['status'] ?? null);
        $this->assertSame('pass', $checks->firstWhere('key', 'backup_recommendation')['status'] ?? null);
        $this->assertSame('fail', $checks->firstWhere('key', 'public_app_url')['status'] ?? null);
    }

    public function test_site_page_renders_vps_deployment_readiness_reference_without_secrets(): void
    {
        config([
            'app.url' => 'http://127.0.0.1:8080',
            'app.debug' => false,
        ]);

        [$user, $site, $device] = $this->network();
        $device->update([
            'push_enabled' => true,
            'push_token_hash' => 'hashed-secret-should-not-render',
        ]);

        $this->actingAs($user->forceFill(['is_platform_admin' => true]))
            ->get(route('sites.show', $site) . '#push-snapshot-monitoring')
            ->assertOk()
            ->assertSee('docs/VPS_PRODUCTION_DEPLOYMENT_RUNBOOK.md')
            ->assertSee('docs/PRODUCTION_ENV_CHECKLIST.md')
            ->assertSee('php artisan macho:production-smoke-test')
            ->assertSee('Public HTTPS deployment must happen before field MikroTik push trial')
            ->assertSee('copy scripts only from the deployed HTTPS app')
            ->assertDontSee('hashed-secret-should-not-render', false);
    }

    public function test_vps_deployment_docs_exist_and_use_placeholders(): void
    {
        foreach ([
            'docs/VPS_PRODUCTION_DEPLOYMENT_RUNBOOK.md',
            'docs/PRODUCTION_ENV_CHECKLIST.md',
        ] as $path) {
            $this->assertFileExists(base_path($path));
        }

        $runbook = file_get_contents(base_path('docs/VPS_PRODUCTION_DEPLOYMENT_RUNBOOK.md'));
        $checklist = file_get_contents(base_path('docs/PRODUCTION_ENV_CHECKLIST.md'));

        $this->assertStringContainsString('Nginx', $runbook);
        $this->assertStringContainsString('php /path/to/artisan schedule:run >> /dev/null 2>&1', $runbook);
        $this->assertStringContainsString('Supervisor', $runbook);
        $this->assertStringContainsString('APP_ENV=production', $checklist);
        $this->assertStringContainsString('APP_URL=https://your-domain.example', $checklist);
        $this->assertStringContainsString('Never commit `.env`', $checklist);
        $this->assertStringContainsString('Rotate push tokens after moving from local development to production', $checklist);
    }

    private function network(): array
    {
        $account = Account::create([
            'company_name' => 'Production Smoke ISP',
            'status' => 'trial',
        ]);

        $user = User::factory()->create([
            'account_id' => $account->id,
            'role' => 'owner',
            'email_verified_at' => now(),
        ]);

        $site = Site::create([
            'account_id' => $account->id,
            'name' => 'Production Smoke Site',
        ]);

        $device = MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => 'Production Smoke Gateway',
            'host' => '10.10.0.1',
            'ssh_port' => 22,
            'username' => 'macho_read',
            'connection_type' => 'ssh',
            'status' => 'online',
        ]);

        return [$user, $site, $device];
    }
}
