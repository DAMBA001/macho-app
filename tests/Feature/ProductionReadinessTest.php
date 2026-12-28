<?php

namespace Tests\Feature;

use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class ProductionReadinessTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_health_endpoint_returns_ok(): void
    {
        $this->get(route('health'))
            ->assertOk()
            ->assertJson([
                'status' => 'ok',
                'app' => config('app.name'),
                'environment' => app()->environment(),
            ])
            ->assertJsonStructure([
                'status',
                'app',
                'environment',
                'timestamp',
            ]);
    }

    public function test_macho_check_command_runs_without_exposing_secrets(): void
    {
        config([
            'app.key' => 'base64:testing-readiness-key',
            'services.mikrotik.scanner_mode' => 'mock',
            'services.mikrotik.python_binary' => 'python',
        ]);

        Plan::create([
            'name' => 'Starter',
            'slug' => 'starter',
            'monthly_price' => 50000,
            'currency' => 'UGX',
            'max_sites' => 1,
            'max_mikrotiks' => 1,
            'max_aps' => 20,
            'supports_continuous_monitoring' => false,
            'supports_alerts' => false,
            'supports_reports' => false,
            'is_active' => true,
        ]);

        $exitCode = Artisan::call('macho:check');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('[PASS] APP_KEY is configured.', $output);
        $this->assertStringContainsString('[PASS] Database connection works.', $output);
        $this->assertStringContainsString('[PASS] Required table exists: plans.', $output);
        $this->assertStringContainsString('[PASS] Route exists for public landing page.', $output);
        $this->assertStringContainsString('[PASS] Route exists for guided setup.', $output);
        $this->assertStringNotContainsString('testing-readiness-key', $output);
        $this->assertStringNotContainsString('DB_PASSWORD', $output);
    }

    public function test_env_example_contains_scanner_and_deployment_keys(): void
    {
        $envExample = file_get_contents(base_path('.env.example'));

        foreach ([
            'APP_NAME',
            'APP_ENV',
            'APP_KEY',
            'APP_DEBUG',
            'APP_URL',
            'DB_CONNECTION',
            'SESSION_DRIVER',
            'CACHE_STORE',
            'QUEUE_CONNECTION',
            'MIKROTIK_SCANNER_MODE',
            'PYTHON_BINARY',
            'LOG_CHANNEL',
            'MAIL_MAILER',
        ] as $key) {
            $this->assertStringContainsString($key . '=', $envExample);
        }
    }

    public function test_deployment_docs_and_readme_exist(): void
    {
        $this->assertFileExists(base_path('README.md'));
        $this->assertFileExists(base_path('docs/DEPLOYMENT.md'));

        $this->assertStringContainsString('MACHO APP', file_get_contents(base_path('README.md')));
        $this->assertStringContainsString('php artisan macho:check', file_get_contents(base_path('docs/DEPLOYMENT.md')));
        $this->assertStringContainsString('php artisan macho:run-monitoring-scans', file_get_contents(base_path('docs/DEPLOYMENT.md')));
    }

    public function test_production_and_github_checklists_exist(): void
    {
        $productionChecklist = base_path('docs/PRODUCTION_CHECKLIST.md');
        $githubChecklist = base_path('docs/GITHUB_PUSH_CHECKLIST.md');

        $this->assertFileExists($productionChecklist);
        $this->assertFileExists($githubChecklist);
        $this->assertStringContainsString('php artisan migrate --force', file_get_contents($productionChecklist));
        $this->assertStringContainsString('dedicated least-privilege read-only MikroTik credentials', file_get_contents($productionChecklist));
        $this->assertStringContainsString('git status --short', file_get_contents($githubChecklist));
        $this->assertStringContainsString('.env', file_get_contents($githubChecklist));
    }

    public function test_demo_and_showcase_documents_exist_and_mark_credentials_as_demo_only(): void
    {
        foreach ([
            'docs/DEMO_SCRIPT.md',
            'docs/PRODUCT_ONE_PAGER.md',
            'docs/SCREENSHOT_CHECKLIST.md',
            'docs/CUSTOMER_PITCH.md',
            'docs/INVESTOR_PITCH.md',
        ] as $path) {
            $this->assertFileExists(base_path($path));
        }

        $demoScript = file_get_contents(base_path('docs/DEMO_SCRIPT.md'));
        $this->assertStringContainsString('local/demo-only', $demoScript);
        $this->assertStringContainsString('/scanner-readiness', $demoScript);
        $this->assertStringContainsString('Read-only', file_get_contents(base_path('docs/PRODUCT_ONE_PAGER.md')));
    }

    public function test_business_documents_exist_and_stay_honest_about_payments_and_read_only_access(): void
    {
        foreach ([
            'docs/BUSINESS_MODEL.md',
            'docs/SALES_FAQ.md',
        ] as $path) {
            $this->assertFileExists(base_path($path));
        }

        $businessModel = file_get_contents(base_path('docs/BUSINESS_MODEL.md'));
        $salesFaq = file_get_contents(base_path('docs/SALES_FAQ.md'));

        $this->assertStringContainsString('Starter', $businessModel);
        $this->assertStringContainsString('Growth ISP', $businessModel);
        $this->assertStringContainsString('Pro ISP', $businessModel);
        $this->assertStringContainsString('Payment integration is coming later', $businessModel);
        $this->assertStringContainsString('one free scan per fingerprint', strtolower($businessModel));
        $this->assertStringContainsString('read-only scanner workflow', $salesFaq);
        $this->assertStringContainsString('does not modify billing systems', $salesFaq);
        $this->assertStringContainsString('Avoid public SSH exposure where possible', $salesFaq);
    }

    public function test_notification_readiness_document_exists_and_does_not_require_provider_secrets(): void
    {
        $path = base_path('docs/NOTIFICATION_READINESS.md');

        $this->assertFileExists($path);

        $contents = file_get_contents($path);

        $this->assertStringContainsString('in-app alerts', $contents);
        $this->assertStringContainsString('External Email, WhatsApp, SMS, and push/mobile notifications are planned', $contents);
        $this->assertStringContainsString('not connected in this MVP', $contents);
        $this->assertStringContainsString('No provider keys, tokens, webhooks, or secrets should be committed', $contents);
    }

    public function test_mobile_pwa_readiness_document_and_manifest_exist(): void
    {
        $this->assertFileExists(base_path('docs/MOBILE_PWA_READINESS.md'));
        $this->assertFileExists(public_path('manifest.webmanifest'));
        $this->assertFileExists(public_path('macho-icon.svg'));

        $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true);

        $this->assertSame('MACHO APP', $manifest['name'] ?? null);
        $this->assertSame('MACHO', $manifest['short_name'] ?? null);
        $this->assertSame('standalone', $manifest['display'] ?? null);
    }

    public function test_real_field_trial_runbook_and_notes_template_exist_and_stay_read_only(): void
    {
        $runbookPath = base_path('docs/REAL_FIELD_TRIAL_RUNBOOK.md');
        $templatePath = base_path('docs/FIELD_TRIAL_NOTES_TEMPLATE.md');

        $this->assertFileExists($runbookPath);
        $this->assertFileExists($templatePath);

        $runbook = file_get_contents($runbookPath);
        $template = file_get_contents($templatePath);

        $this->assertStringContainsString('Do not add MikroTik write/configuration commands', $runbook);
        $this->assertStringContainsString('MIKROTIK_SCANNER_MODE=real', $runbook);
        $this->assertStringContainsString('macho:scanner-check', $runbook);
        $this->assertStringContainsString('Build chains manually in physical order', $runbook);
        $this->assertStringContainsString('MIKROTIK_SCANNER_MODE=mock', $runbook);
        $this->assertStringContainsString('Do not record real passwords', $template);
        $this->assertStringContainsString('NAT/router-mode blind spots', $template);
        $this->assertStringContainsString('Fault Check', $template);
    }
}
