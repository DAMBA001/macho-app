<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\DetectedDevice;
use App\Models\MikrotikDevice;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\User;
use App\Services\ScannerReadinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class ScannerReadinessTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_scanner_readiness_page_loads_for_owner_and_admin(): void
    {
        [$owner, $account] = $this->createAccountWithUser('owner');
        $admin = $this->createUser($account, 'admin', 'admin@example.com');
        $this->createSiteAndDevice($account);

        $this->actingAs($owner)
            ->get(route('scanner-readiness.index'))
            ->assertOk()
            ->assertSee('Scanner Readiness')
            ->assertSee('Read-only safety notice')
            ->assertSee('/system identity print');

        $this->actingAs($admin)
            ->get(route('scanner-readiness.index'))
            ->assertOk()
            ->assertSee('Scanner Readiness');
    }

    public function test_viewer_cannot_access_scanner_readiness(): void
    {
        [, $account] = $this->createAccountWithUser('owner');
        $viewer = $this->createUser($account, 'viewer', 'viewer@example.com');

        $this->actingAs($viewer)
            ->get(route('scanner-readiness.index'))
            ->assertForbidden();
    }

    public function test_scanner_check_command_runs_without_exposing_secrets(): void
    {
        config([
            'services.mikrotik.scanner_mode' => 'mock',
            'services.mikrotik.python_binary' => 'python',
        ]);

        $exitCode = Artisan::call('macho:scanner-check');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Scanner mode is mock', $output);
        $this->assertStringContainsString('No forbidden MikroTik write/config commands found', $output);
        $this->assertStringNotContainsString('password', strtolower($output));
        $this->assertStringNotContainsString('secret', strtolower($output));
    }

    public function test_real_scanner_diagnostics_sanitize_python_failures(): void
    {
        config([
            'services.mikrotik.scanner_mode' => 'real',
            'services.mikrotik.python_binary' => 'definitely-missing-python-binary',
        ]);

        [, $account] = $this->createAccountWithUser('owner');
        $device = $this->createSiteAndDevice($account);
        $device->update(['host' => '8.8.4.4']);

        $result = app(\App\Services\MikrotikScannerService::class)->testConnection($device);

        $this->assertFalse($result['success']);
        $this->assertSame('python_binary_invalid', $result['error_code']);
        $this->assertSame('Python binary invalid.', $result['safe_message']);
        $this->assertStringNotContainsString('testing-password', json_encode($result));
    }

    public function test_site_page_renders_scanner_mode_badge(): void
    {
        config(['services.mikrotik.scanner_mode' => 'mock']);
        [$owner, $account] = $this->createAccountWithUser('owner');
        $device = $this->createSiteAndDevice($account);

        $this->actingAs($owner)
            ->get(route('sites.show', $device->site))
            ->assertOk()
            ->assertSee('Mock scanner mode');

        config(['services.mikrotik.scanner_mode' => 'real']);

        $this->actingAs($owner)
            ->get(route('sites.show', $device->site))
            ->assertOk()
            ->assertSee('Real read-only scanner mode');
    }

    public function test_scanner_readiness_page_includes_real_hardware_checklist(): void
    {
        [$owner] = $this->createAccountWithUser('owner');

        $this->actingAs($owner->forceFill(['is_platform_admin' => true]))
            ->get(route('scanner-readiness.index'))
            ->assertOk()
            ->assertSee('Step 1:')
            ->assertSee('MIKROTIK_SCANNER_MODE=real', false)
            ->assertSee('Step 9:')
            ->assertSee('Return to mock mode if testing is done')
            ->assertSee('artisan macho:scanner-check');
    }

    public function test_real_mode_field_trial_guidance_is_available_without_changing_scanner_behavior(): void
    {
        config(['services.mikrotik.scanner_mode' => 'real']);
        [$owner, $account] = $this->createAccountWithUser('owner');
        $device = $this->createSiteAndDevice($account);

        $scan = ScanResult::create([
            'account_id' => $account->id,
            'site_id' => $device->site_id,
            'mikrotik_device_id' => $device->id,
            'scan_type' => 'free',
            'scan_status' => 'success',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        $this->actingAs($owner)
            ->get(route('scanner-readiness.index'))
            ->assertOk()
            ->assertSee('Field trial checklist')
            ->assertDontSee('Mock mode: no hardware contact', false)
            ->assertSee('Real mode: verify results');

        $this->actingAs($owner)
            ->get(route('scan-results.show', $scan))
            ->assertOk()
            ->assertSee('Real-mode validation required')
            ->assertSee('confidence score identifies a candidate', false);

        $this->actingAs($owner)
            ->get(route('chains.create'))
            ->assertOk()
            ->assertSee('Physical order matters')
            ->assertSee('position 1', false);
    }

    public function test_real_mode_scanner_check_prints_field_trial_next_steps(): void
    {
        config([
            'services.mikrotik.scanner_mode' => 'real',
            'services.mikrotik.python_binary' => 'definitely-missing-python-binary',
        ]);

        Artisan::call('macho:scanner-check');
        $output = Artisan::output();

        $this->assertStringContainsString('Field trial next steps (read-only):', $output);
        $this->assertStringContainsString('Build chains in physical order', $output);
        $this->assertStringNotContainsString('password', strtolower($output));
    }

    public function test_scan_result_groups_devices_and_displays_detection_reasons(): void
    {
        [$owner, $account] = $this->createAccountWithUser('owner');
        $device = $this->createSiteAndDevice($account);
        $scan = ScanResult::create([
            'account_id' => $account->id,
            'site_id' => $device->site_id,
            'mikrotik_device_id' => $device->id,
            'scan_type' => 'free',
            'scan_status' => 'success',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        DetectedDevice::create([
            'account_id' => $account->id,
            'site_id' => $device->site_id,
            'mikrotik_device_id' => $device->id,
            'scan_result_id' => $scan->id,
            'mac_address' => 'C0:25:E9:10:11:01',
            'vendor' => 'TP-Link',
            'source_bridge' => true,
            'confidence_score' => 90,
            'device_category' => 'likely_ap',
            'detection_reasons' => ['Seen in bridge host table', 'Hostname resembles AP, CPE, radio, or infrastructure equipment'],
            'detection_warnings' => ['Needs field verification before confirming as an AP.'],
        ]);
        DetectedDevice::create([
            'account_id' => $account->id,
            'site_id' => $device->site_id,
            'mikrotik_device_id' => $device->id,
            'scan_result_id' => $scan->id,
            'mac_address' => 'AA:BB:CC:DD:EE:01',
            'vendor' => 'Unknown',
            'confidence_score' => 0,
            'device_category' => 'router',
            'detection_reasons' => ['Gateway interface MAC; not an AP candidate'],
        ]);
        DetectedDevice::create([
            'account_id' => $account->id,
            'site_id' => $device->site_id,
            'mikrotik_device_id' => $device->id,
            'scan_result_id' => $scan->id,
            'mac_address' => '00:11:22:33:44:55',
            'vendor' => 'Unknown',
            'confidence_score' => 0,
            'device_category' => 'ignored',
            'ignored' => true,
            'detection_reasons' => ['Ignored after field review'],
        ]);

        $this->actingAs($owner)
            ->get(route('scan-results.show', $scan))
            ->assertOk()
            ->assertSee('High-confidence AP candidates')
            ->assertSee('Routers / gateway-like devices')
            ->assertSee('Ignored devices')
            ->assertSee('Hostname resembles AP, CPE, radio, or infrastructure equipment')
            ->assertSee('Needs field verification')
            ->assertSee('Gateway interface MAC; not an AP candidate');
    }

    public function test_forbidden_command_guard_passes_for_scanner_script(): void
    {
        $readiness = app(ScannerReadinessService::class);

        $this->assertTrue($readiness->scriptExists());
        $this->assertSame(ScannerReadinessService::ALLOWED_COMMANDS, $readiness->configuredCommands());
        $this->assertTrue($readiness->commandListMatchesAllowed());
        $this->assertSame([], $readiness->forbiddenCommandFindings());
    }

    public function test_real_mikrotik_testing_docs_exist(): void
    {
        $path = base_path('docs/REAL_MIKROTIK_TESTING.md');

        $this->assertFileExists($path);
        $contents = file_get_contents($path);

        $this->assertStringContainsString('MIKROTIK_SCANNER_MODE=real', $contents);
        $this->assertStringContainsString('read-only', strtolower($contents));
        $this->assertStringContainsString('/ip arp print terse', $contents);
        $this->assertStringContainsString('KEX error', $contents);
        $this->assertStringContainsString('No bridge hosts found', $contents);
        $this->assertStringContainsString('Windows firewall', $contents);
    }

    private function createAccountWithUser(string $role): array
    {
        $account = Account::create([
            'company_name' => 'Scanner Test Co',
            'status' => 'trial',
        ]);

        $user = $this->createUser($account, $role, $role . '@example.com');

        if ($role === 'owner') {
            $account->update(['owner_user_id' => $user->id]);
        }

        return [$user, $account];
    }

    private function createUser(Account $account, string $role, string $email): User
    {
        return User::factory()->create([
            'account_id' => $account->id,
            'name' => ucfirst($role) . ' User',
            'email' => $email,
            'role' => $role,
            'email_verified_at' => now(),
        ]);
    }

    private function createSiteAndDevice(Account $account): MikrotikDevice
    {
        $site = Site::create([
            'account_id' => $account->id,
            'name' => 'Scanner Test Site',
            'status' => 'active',
        ]);

        return MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => 'Scanner Test MikroTik',
            'host' => '192.168.88.1',
            'ssh_port' => 22,
            'username' => 'readonly',
            'encrypted_password' => 'testing-password',
            'connection_type' => 'ssh',
            'status' => 'pending',
        ]);
    }
}
