<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class MobilePwaReadinessTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_public_layout_includes_pwa_metadata_and_manifest_loads(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('manifest.webmanifest')
            ->assertSee('theme-color')
            ->assertSee('MACHO APP');

        $this->get('/manifest.webmanifest')
            ->assertOk()
            ->assertJsonPath('name', 'MACHO APP')
            ->assertJsonPath('short_name', 'MACHO')
            ->assertJsonPath('display', 'standalone')
            ->assertSee('/macho-icon.svg', false);

        $this->get('/macho-icon.svg')
            ->assertOk()
            ->assertSee('<svg', false);
    }

    public function test_authenticated_dashboard_includes_pwa_metadata_without_service_worker_claims(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('manifest.webmanifest')
            ->assertSee('theme-color')
            ->assertDontSee('serviceWorker.register')
            ->assertDontSee('offline monitoring');
    }

    public function test_mobile_pwa_readiness_doc_exists_and_is_honest(): void
    {
        $path = base_path('docs/MOBILE_PWA_READINESS.md');

        $this->assertFileExists($path);

        $contents = file_get_contents($path);

        $this->assertStringContainsString('mobile-friendly web app', $contents);
        $this->assertStringContainsString('PWA metadata readiness only', $contents);
        $this->assertStringContainsString('No service worker is registered', $contents);
        $this->assertStringContainsString('Push notifications are not active', $contents);
        $this->assertStringContainsString('server must be running', $contents);
    }
}
