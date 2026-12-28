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

class DeploymentReadinessTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_deployment_readiness_reports_local_app_url_not_ready(): void
    {
        config([
            'app.url' => 'http://127.0.0.1:8080',
            'app.debug' => false,
        ]);

        $result = app(DeploymentReadinessService::class)->evaluate();

        $this->assertSame('not_ready', $result['status']);
        $this->assertSame('fail', collect($result['checks'])->firstWhere('key', 'public_app_url')['status']);
        $this->assertSame('fail', collect($result['checks'])->firstWhere('key', 'https')['status']);
        $this->assertStringContainsString('Field MikroTik', collect($result['checks'])->firstWhere('key', 'public_app_url')['message']);
    }

    public function test_public_url_helper_detects_private_local_http_and_public_https(): void
    {
        $service = app(DeploymentReadinessService::class);

        $this->assertTrue($service->classifyPublicUrl('https://localhost')['is_local_or_private']);
        $this->assertTrue($service->classifyPublicUrl('https://10.10.0.1')['is_local_or_private']);
        $this->assertTrue($service->classifyPublicUrl('https://172.16.0.1')['is_local_or_private']);
        $this->assertTrue($service->classifyPublicUrl('https://192.168.1.20')['is_local_or_private']);
        $this->assertTrue($service->classifyPublicUrl('https://routerwatch.local')['is_local_or_private']);
        $this->assertTrue($service->classifyPublicUrl('http://push.example.com')['is_public_http']);
        $this->assertTrue($service->classifyPublicUrl('https://push.example.com')['is_public_https']);
    }

    public function test_deployment_readiness_command_outputs_json_without_secrets(): void
    {
        config([
            'app.url' => 'http://127.0.0.1:8080',
            'app.debug' => false,
            'database.connections.sqlite.password' => 'super-secret-db-password',
        ]);

        $exitCode = Artisan::call('macho:deployment-readiness', [
            '--json' => true,
        ]);
        $output = Artisan::output();
        $payload = json_decode($output, true);

        $this->assertSame(1, $exitCode);
        $this->assertSame('not_ready', $payload['status'] ?? null);
        $this->assertStringContainsString('127.0.0.1', $output);
        $this->assertStringNotContainsString('super-secret-db-password', $output);
        $this->assertStringNotContainsString('push_token_hash', $output);
    }

    public function test_site_page_renders_public_https_deployment_panel_without_tokens(): void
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
            ->assertSee('Public HTTPS deployment readiness')
            ->assertSee('Local 127.0.0.1 is okay for development only')
            ->assertSee('Field MikroTik push monitoring requires public HTTPS')
            ->assertSee('Set APP_URL=https://your-domain.')
            ->assertSee('Rotate or generate the push token after deployment')
            ->assertDontSee('hashed-secret-should-not-render', false);
    }

    public function test_public_https_readiness_document_exists(): void
    {
        $path = base_path('docs/PUBLIC_HTTPS_DEPLOYMENT_READINESS.md');

        $this->assertFileExists($path);

        $contents = file_get_contents($path);

        $this->assertStringContainsString('php artisan macho:deployment-readiness', $contents);
        $this->assertStringContainsString('APP_URL=https://your-domain', $contents);
        $this->assertStringContainsString('Start with the heartbeat script', $contents);
    }

    private function network(): array
    {
        $account = Account::create([
            'company_name' => 'Deployment Test ISP',
            'status' => 'trial',
        ]);

        $user = User::factory()->create([
            'account_id' => $account->id,
            'role' => 'owner',
            'email_verified_at' => now(),
        ]);

        $site = Site::create([
            'account_id' => $account->id,
            'name' => 'Deployment Test Site',
        ]);

        $device = MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => 'Deployment Test Gateway',
            'host' => '10.10.0.1',
            'ssh_port' => 22,
            'username' => 'macho_read',
            'connection_type' => 'ssh',
            'status' => 'online',
        ]);

        return [$user, $site, $device];
    }
}
