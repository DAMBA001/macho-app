<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\DeviceObservation;
use App\Models\MikrotikDevice;
use App\Models\MikrotikPushSnapshot;
use App\Models\PushMonitoringFieldTrial;
use App\Models\Site;
use App\Models\User;
use App\Services\PushMonitoringFieldTrialService;
use App\Services\RouterOsPushScriptGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class PushSnapshotMonitoringTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    protected function tearDown(): void
    {
        URL::forceRootUrl(null);
        URL::forceScheme(null);

        parent::tearDown();
    }

    public function test_token_generation_stores_hash_and_shows_raw_token_once(): void
    {
        [$user, $site, $device] = $this->network();

        $this->actingAs($user)
            ->patch(route('mikrotik-devices.push-monitoring.update', [$site, $device]), [
                'push_action' => 'enable',
            ])
            ->assertRedirect()
            ->assertSessionHas('push_token_device_id', $device->id)
            ->assertSessionHas('push_token_once');

        $token = session('push_token_once');
        $device->refresh();

        $this->assertTrue($device->push_enabled);
        $this->assertNotSame($token, $device->push_token_hash);
        $this->assertTrue(Hash::check($token, $device->push_token_hash));
        $this->assertNotNull($device->push_token_last_rotated_at);
    }

    public function test_routeros_script_generator_keeps_basic_and_full_scripts_available(): void
    {
        [, , $device] = $this->network();

        $scripts = app(RouterOsPushScriptGenerator::class)->bundle($device);

        $this->assertStringContainsString(route('api.mikrotik.snapshots.store', $device), $scripts['basic_script']);
        $this->assertStringContainsString(RouterOsPushScriptGenerator::TOKEN_PLACEHOLDER, $scripts['basic_script']);
        $this->assertStringContainsString('basic heartbeat push snapshot', $scripts['basic_script']);
        $this->assertStringContainsString('RouterOS v7 full snapshot script', $scripts['full_script']);
        $this->assertStringContainsString('/interface print as-value', $scripts['full_script']);
        $this->assertStringContainsString('/interface bridge host print as-value', $scripts['full_script']);
        $this->assertStringContainsString('/ip arp print as-value', $scripts['full_script']);
        $this->assertStringContainsString('/ip dhcp-server lease print as-value', $scripts['full_script']);
        $this->assertStringContainsString('Manual optional', $scripts['scheduler_snippet']);
    }

    public function test_routeros_script_generator_uses_one_time_token_only_when_passed(): void
    {
        [, , $device] = $this->network();

        $withoutToken = app(RouterOsPushScriptGenerator::class)->bundle($device);
        $withToken = app(RouterOsPushScriptGenerator::class)->bundle($device, 'macho_one_time_secret');

        $this->assertStringNotContainsString('macho_one_time_secret', $withoutToken['basic_script']);
        $this->assertStringContainsString(RouterOsPushScriptGenerator::TOKEN_PLACEHOLDER, $withoutToken['full_script']);
        $this->assertStringContainsString('macho_one_time_secret', $withToken['basic_script']);
        $this->assertStringContainsString('macho_one_time_secret', $withToken['full_script']);
    }

    public function test_push_readiness_fails_on_localhost_app_url(): void
    {
        URL::forceRootUrl('http://127.0.0.1:8000');
        URL::forceScheme('http');
        [, , $device] = $this->network();
        $this->enablePush($device);

        $result = app(\App\Services\PushMonitoringReadinessService::class)->evaluate($device);

        $this->assertSame('not_ready', $result['status']);
        $this->assertSame('fail', collect($result['checks'])->firstWhere('key', 'endpoint_reachability')['status']);
        $this->assertStringContainsString('field MikroTik cannot reach', collect($result['checks'])->firstWhere('key', 'endpoint_reachability')['message']);
    }

    public function test_push_readiness_detects_private_and_local_hosts(): void
    {
        $service = app(\App\Services\PushMonitoringReadinessService::class);

        $this->assertTrue($service->classifyEndpoint('https://192.168.1.10/api/v1/mikrotik/1/snapshots')['is_local_or_private']);
        $this->assertTrue($service->classifyEndpoint('https://routerwatch.test/api/v1/mikrotik/1/snapshots')['is_local_or_private']);
        $this->assertTrue($service->classifyEndpoint('https://routerwatch.local/api/v1/mikrotik/1/snapshots')['is_local_or_private']);
        $this->assertFalse($service->classifyEndpoint('https://push.example.com/api/v1/mikrotik/1/snapshots')['is_local_or_private']);
    }

    public function test_push_readiness_warns_on_http_public_url(): void
    {
        URL::forceRootUrl('http://push.example.com');
        URL::forceScheme('http');
        [, , $device] = $this->network();
        $this->enablePush($device);
        $this->createPushSnapshot($device, $this->payload(), now());

        $result = app(\App\Services\PushMonitoringReadinessService::class)->evaluate($device->refresh());

        $this->assertSame('warning', $result['status']);
        $this->assertSame('warn', collect($result['checks'])->firstWhere('key', 'https')['status']);
    }

    public function test_push_readiness_passes_on_https_public_url_with_recent_full_snapshot(): void
    {
        URL::forceRootUrl('https://push.example.com');
        URL::forceScheme('https');
        [, , $device] = $this->network();
        $this->enablePush($device);
        $this->createPushSnapshot($device, $this->payload(), now());

        $result = app(\App\Services\PushMonitoringReadinessService::class)->evaluate($device->refresh());

        $this->assertSame('ready', $result['status']);
        $this->assertSame('Ready for field pilot', $result['label']);
        $this->assertSame('full', $result['snapshot_quality']['mode']);
    }

    public function test_push_readiness_requires_enabled_push_and_token(): void
    {
        URL::forceRootUrl('https://push.example.com');
        URL::forceScheme('https');
        [, , $device] = $this->network();

        $disabled = app(\App\Services\PushMonitoringReadinessService::class)->evaluate($device);
        $this->assertSame('not_ready', $disabled['status']);
        $this->assertSame('fail', collect($disabled['checks'])->firstWhere('key', 'push_token')['status']);

        $device->update(['push_enabled' => true, 'push_token_hash' => null]);
        $missingToken = app(\App\Services\PushMonitoringReadinessService::class)->evaluate($device->refresh());

        $this->assertSame('not_ready', $missingToken['status']);
        $this->assertSame('Push token missing', collect($missingToken['checks'])->firstWhere('key', 'push_token')['title']);
    }

    public function test_push_readiness_warns_without_last_push(): void
    {
        URL::forceRootUrl('https://push.example.com');
        URL::forceScheme('https');
        [, , $device] = $this->network();
        $this->enablePush($device);

        $result = app(\App\Services\PushMonitoringReadinessService::class)->evaluate($device);

        $this->assertSame('warning', $result['status']);
        $this->assertSame('warn', collect($result['checks'])->firstWhere('key', 'last_push')['status']);
    }

    public function test_heartbeat_snapshot_is_acceptable_but_not_full_readiness(): void
    {
        URL::forceRootUrl('https://push.example.com');
        URL::forceScheme('https');
        [, , $device] = $this->network();
        $this->enablePush($device);
        $this->createPushSnapshot($device, $this->heartbeatPayload(), now());

        $result = app(\App\Services\PushMonitoringReadinessService::class)->evaluate($device->refresh());

        $this->assertSame('warning', $result['status']);
        $this->assertSame('heartbeat', $result['snapshot_quality']['mode']);
        $this->assertSame('Heartbeat-only snapshots', collect($result['checks'])->firstWhere('key', 'snapshot_quality')['title']);
    }

    public function test_rotating_token_invalidates_old_token(): void
    {
        [$user, $site, $device] = $this->network();

        $this->actingAs($user)->patch(route('mikrotik-devices.push-monitoring.update', [$site, $device]), [
            'push_action' => 'enable',
        ]);
        $oldToken = session('push_token_once');

        $this->actingAs($user)->patch(route('mikrotik-devices.push-monitoring.update', [$site, $device]), [
            'push_action' => 'rotate',
        ]);
        $newToken = session('push_token_once');

        $this->postJson(route('api.mikrotik.snapshots.store', $device), $this->payload(), [
            'Authorization' => 'Bearer ' . $oldToken,
        ])->assertUnauthorized();

        $this->postJson(route('api.mikrotik.snapshots.store', $device), $this->payload(), [
            'Authorization' => 'Bearer ' . $newToken,
        ])->assertOk();
    }

    public function test_disabled_push_rejects_snapshot_even_with_valid_token(): void
    {
        [$user, $site, $device] = $this->network();

        $this->actingAs($user)->patch(route('mikrotik-devices.push-monitoring.update', [$site, $device]), [
            'push_action' => 'enable',
        ]);
        $token = session('push_token_once');

        $this->actingAs($user)->patch(route('mikrotik-devices.push-monitoring.update', [$site, $device]), [
            'push_action' => 'disable',
        ]);

        $this->postJson(route('api.mikrotik.snapshots.store', $device), $this->payload(), [
            'Authorization' => 'Bearer ' . $token,
        ])->assertForbidden();

        $this->assertFalse($device->fresh()->push_enabled);
        $this->assertNull($device->fresh()->push_token_hash);
    }

    public function test_invalid_token_is_rejected_and_valid_token_does_not_require_web_auth(): void
    {
        [$user, $site, $device] = $this->network();

        $this->actingAs($user)->patch(route('mikrotik-devices.push-monitoring.update', [$site, $device]), [
            'push_action' => 'enable',
        ]);
        $token = session('push_token_once');
        auth()->logout();

        $this->postJson(route('api.mikrotik.snapshots.store', $device), $this->payload(), [
            'Authorization' => 'Bearer wrong-token',
        ])->assertUnauthorized();

        $response = $this->postJson(route('api.mikrotik.snapshots.store', $device), $this->payload(), [
            'X-Macho-Push-Token' => $token,
        ])->assertOk()
            ->assertJson([
                'ok' => true,
                'observations_touched' => 1,
            ]);

        $response->assertDontSee($token);
    }

    public function test_valid_snapshot_creates_snapshot_record_updates_device_and_observations(): void
    {
        [$user, $site, $device] = $this->network();

        $this->actingAs($user)->patch(route('mikrotik-devices.push-monitoring.update', [$site, $device]), [
            'push_action' => 'enable',
        ]);
        $token = session('push_token_once');

        $this->postJson(route('api.mikrotik.snapshots.store', $device), $this->payload(), [
            'Authorization' => 'Bearer ' . $token,
        ])->assertOk()
            ->assertJsonStructure([
                'ok',
                'snapshot_id',
                'observations_touched',
                'received_at',
            ]);

        $this->assertDatabaseCount('mikrotik_push_snapshots', 1);
        $this->assertDatabaseHas('mikrotik_push_snapshots', [
            'account_id' => $device->account_id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'identity' => 'MAKARIOS-MUKONO',
            'status' => 'processed',
            'observations_touched' => 1,
        ]);

        $device->refresh();
        $this->assertSame('MAKARIOS-MUKONO', $device->router_identity);
        $this->assertSame('7.23.1', $device->routeros_version);
        $this->assertSame('RB951Ui-2HnD', $device->board_name);
        $this->assertNotNull($device->last_push_seen_at);
        $this->assertNotNull($device->last_push_ip);

        $observation = DeviceObservation::firstOrFail();
        $this->assertSame('58:B4:BB:F1:70:9C', $observation->mac_address);
        $this->assertSame('10.10.255.254', $observation->ip_address);
        $this->assertSame('EW1200-F1709C', $observation->hostname);
        $this->assertSame('ether3', $observation->bridge_interface);
        $this->assertSame('possible_ap', $observation->device_category);
        $this->assertSame('Medium', $observation->confidence_band);
        $this->assertSame(1, $observation->seen_count);
        $this->assertSame('push_snapshot', $observation->source);
        $this->assertTrue($observation->evidence_json['source_bridge']);
        $this->assertTrue($observation->evidence_json['source_arp']);
        $this->assertTrue($observation->evidence_json['source_dhcp']);
    }

    public function test_heartbeat_only_payload_is_accepted_without_observations(): void
    {
        [$user, $site, $device] = $this->network();

        $this->actingAs($user)->patch(route('mikrotik-devices.push-monitoring.update', [$site, $device]), [
            'push_action' => 'enable',
        ]);
        $token = session('push_token_once');

        $this->postJson(route('api.mikrotik.snapshots.store', $device), [
            'identity' => 'MAKARIOS-MUKONO',
            'routeros_version' => '7.23.1',
            'model' => 'RB951Ui-2HnD',
            'uptime' => '7h4m57s',
            'cpu_load' => 23,
            'free_memory' => 12345678,
            'total_memory' => 67108864,
            'interfaces' => [],
            'bridge_hosts' => [],
            'arp_entries' => [],
            'dhcp_leases' => [],
            'captured_at' => null,
        ], [
            'Authorization' => 'Bearer ' . $token,
        ])->assertOk()
            ->assertJson([
                'ok' => true,
                'observations_touched' => 0,
            ]);

        $this->assertDatabaseCount('mikrotik_push_snapshots', 1);
        $this->assertDatabaseCount('device_observations', 0);
    }

    public function test_unknown_push_payload_fields_are_ignored(): void
    {
        [$user, $site, $device] = $this->network();

        $this->actingAs($user)->patch(route('mikrotik-devices.push-monitoring.update', [$site, $device]), [
            'push_action' => 'enable',
        ]);
        $token = session('push_token_once');

        $this->postJson(route('api.mikrotik.snapshots.store', $device), $this->payload([
            'token' => 'should-not-be-stored',
            'secret' => 'should-not-be-stored',
        ]), [
            'Authorization' => 'Bearer ' . $token,
        ])->assertOk();

        $payload = MikrotikPushSnapshot::firstOrFail()->payload_json;

        $this->assertArrayNotHasKey('token', $payload);
        $this->assertArrayNotHasKey('secret', $payload);
    }

    public function test_oversized_array_payload_returns_422(): void
    {
        [$user, $site, $device] = $this->network();

        $this->actingAs($user)->patch(route('mikrotik-devices.push-monitoring.update', [$site, $device]), [
            'push_action' => 'enable',
        ]);
        $token = session('push_token_once');

        $this->postJson(route('api.mikrotik.snapshots.store', $device), $this->payload([
            'bridge_hosts' => array_fill(0, 1025, ['mac_address' => '58:B4:BB:F1:70:9C']),
        ]), [
            'Authorization' => 'Bearer ' . $token,
        ])->assertStatus(422);
    }

    public function test_same_mac_updates_existing_observation_without_duplicates(): void
    {
        [$user, $site, $device] = $this->network();

        $this->actingAs($user)->patch(route('mikrotik-devices.push-monitoring.update', [$site, $device]), [
            'push_action' => 'enable',
        ]);
        $token = session('push_token_once');

        $this->postJson(route('api.mikrotik.snapshots.store', $device), $this->payload(), [
            'Authorization' => 'Bearer ' . $token,
        ])->assertOk();

        $updated = $this->payload([
            'dhcp_leases' => [[
                'mac_address' => '58-b4-bb-f1-70-9c',
                'ip_address' => '10.10.255.10',
                'hostname' => 'AP-New-Name',
                'status' => 'bound',
            ]],
        ]);

        $this->postJson(route('api.mikrotik.snapshots.store', $device), $updated, [
            'Authorization' => 'Bearer ' . $token,
        ])->assertOk();

        $this->assertDatabaseCount('device_observations', 1);

        $observation = DeviceObservation::firstOrFail();
        $this->assertSame(2, $observation->seen_count);
        $this->assertSame('10.10.255.10', $observation->ip_address);
        $this->assertSame('AP-New-Name', $observation->hostname);
    }

    public function test_malformed_json_returns_422(): void
    {
        [$user, $site, $device] = $this->network();

        $this->actingAs($user)->patch(route('mikrotik-devices.push-monitoring.update', [$site, $device]), [
            'push_action' => 'enable',
        ]);
        $token = session('push_token_once');

        $this->call('POST', route('api.mikrotik.snapshots.store', $device), [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'CONTENT_TYPE' => 'application/json',
        ], '{"identity":')
            ->assertStatus(422);
    }

    public function test_site_page_renders_push_script_sections_and_safety_notes(): void
    {
        [$user, $site] = $this->network();

        $this->actingAs($user)
            ->get(route('sites.show', $site) . '#push-snapshot-monitoring')
            ->assertOk()
            ->assertSee('Basic heartbeat script')
            ->assertSee('RouterOS v7 full snapshot script')
            ->assertSee('Optional scheduler example')
            ->assertSee('Security notes')
            ->assertSee('Troubleshooting notes')
            ->assertSee('Token is shown only once')
            ->assertSee('MACHO APP never creates this scheduler on the router');
    }

    public function test_site_page_renders_field_deployment_readiness_without_secrets(): void
    {
        URL::forceRootUrl('https://push.example.com');
        URL::forceScheme('https');
        [$user, $site, $device] = $this->network();
        $hash = $this->enablePush($device, 'macho_super_secret_token');

        $this->actingAs($user)
            ->get(route('sites.show', $site) . '#push-snapshot-monitoring')
            ->assertOk()
            ->assertSee('Field deployment readiness')
            ->assertSee('Before going to site')
            ->assertSee('At site')
            ->assertSee('Rollback')
            ->assertSee('Needs review before field pilot', false)
            ->assertDontSee('macho_super_secret_token', false)
            ->assertDontSee($hash, false);
    }

    public function test_site_page_renders_push_field_trial_controls_without_secrets(): void
    {
        URL::forceRootUrl('https://push.example.com');
        URL::forceScheme('https');
        [$user, $site, $device] = $this->network();
        $hash = $this->enablePush($device, 'macho_field_trial_secret');

        $this->actingAs($user)
            ->get(route('sites.show', $site) . '#push-snapshot-monitoring')
            ->assertOk()
            ->assertSee('Push monitoring field trial')
            ->assertSee('Create / reset trial')
            ->assertSee('Mark preflight reviewed')
            ->assertSee('Verify heartbeat')
            ->assertSee('Verify full snapshot')
            ->assertSee('Field trial runbook')
            ->assertSee('Viewing this page and using these controls does not contact the MikroTik', false)
            ->assertDontSee('macho_field_trial_secret', false)
            ->assertDontSee($hash, false);
    }

    public function test_push_field_trial_record_can_be_created_from_site_page(): void
    {
        [$user, $site, $device] = $this->network();

        $this->actingAs($user)
            ->patch(route('mikrotik-devices.push-field-trial.update', [$site, $device]), [
                'trial_action' => 'create',
            ])
            ->assertRedirect(route('sites.show', $site));

        $this->assertDatabaseHas('push_monitoring_field_trials', [
            'account_id' => $device->account_id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $device->id,
            'status' => 'planned',
            'script_mode' => 'heartbeat',
            'planned_interval_minutes' => 10,
        ]);
    }

    public function test_no_routeros_script_auto_install_route_exists(): void
    {
        $matchingRoutes = collect(Route::getRoutes())
            ->filter(fn ($route) => str_contains($route->uri(), 'install') && str_contains($route->uri(), 'routeros'));

        $this->assertCount(0, $matchingRoutes);
    }

    public function test_simulator_command_ingests_fake_full_snapshot_without_token(): void
    {
        [, , $device] = $this->network();

        $this->artisan('macho:simulate-routeros-push', ['mikrotikDevice' => $device->id])
            ->expectsOutput('Local fake RouterOS push snapshot ingested.')
            ->expectsOutput('observations_touched: 1')
            ->assertExitCode(0);

        $this->assertDatabaseCount('mikrotik_push_snapshots', 1);
        $this->assertDatabaseCount('device_observations', 1);
    }

    public function test_push_readiness_command_is_local_only_and_hides_secrets(): void
    {
        URL::forceRootUrl('https://push.example.com');
        URL::forceScheme('https');
        [, , $device] = $this->network();
        $hash = $this->enablePush($device, 'macho_command_secret');

        Artisan::call('macho:push-readiness', ['mikrotikDevice' => $device->id]);

        $output = Artisan::output();

        $this->assertStringContainsString('Push monitoring readiness:', $output);
        $this->assertStringContainsString('no MikroTik gateway was contacted', $output);
        $this->assertStringNotContainsString('macho_command_secret', $output);
        $this->assertStringNotContainsString($hash, $output);
    }

    public function test_push_readiness_json_command_outputs_structured_status(): void
    {
        URL::forceRootUrl('https://push.example.com');
        URL::forceScheme('https');
        [, , $device] = $this->network();
        $this->enablePush($device);

        Artisan::call('macho:push-readiness', [
            'mikrotikDevice' => $device->id,
            '--json' => true,
        ]);

        $decoded = json_decode(Artisan::output(), true);

        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('status', $decoded);
        $this->assertArrayHasKey('checks', $decoded);
        $this->assertArrayHasKey('recommendations', $decoded);
    }

    public function test_localhost_app_url_marks_field_trial_not_ready(): void
    {
        URL::forceRootUrl('http://127.0.0.1');
        URL::forceScheme('http');
        [, , $device] = $this->network();

        $summary = app(PushMonitoringFieldTrialService::class)->summary($device);
        $publicUrlCheck = collect($summary['checklist'])->firstWhere('key', 'public_https_url_ready');

        $this->assertSame('not_ready', $summary['readiness']['status']);
        $this->assertFalse($publicUrlCheck['complete']);
    }

    public function test_heartbeat_verification_uses_recent_empty_snapshot_only(): void
    {
        [, , $device] = $this->network();
        $service = app(PushMonitoringFieldTrialService::class);
        $trial = $service->latestOrCreate($device);
        $this->createPushSnapshot($device, $this->heartbeatPayload(), now());

        $updated = $service->recordHeartbeatVerification($trial);

        $this->assertSame('heartbeat_verified', $updated->status);
        $this->assertNotNull($updated->heartbeat_verified_at);
        $this->assertNull($updated->full_snapshot_verified_at);
    }

    public function test_heartbeat_verification_rejects_stale_snapshot(): void
    {
        [, , $device] = $this->network();
        $service = app(PushMonitoringFieldTrialService::class);
        $trial = $service->latestOrCreate($device);
        $this->createPushSnapshot($device, $this->heartbeatPayload(), now()->subDays(2));

        $updated = $service->recordHeartbeatVerification($trial);

        $this->assertSame('failed', $updated->status);
        $this->assertStringContainsString('No recent local push snapshot', $updated->last_error);
    }

    public function test_full_snapshot_verification_requires_richer_arrays(): void
    {
        [, , $device] = $this->network();
        $service = app(PushMonitoringFieldTrialService::class);
        $trial = $service->latestOrCreate($device);

        $this->createPushSnapshot($device, $this->heartbeatPayload(), now());
        $failed = $service->recordFullSnapshotVerification($trial);

        $this->assertSame('failed', $failed->status);
        $this->assertStringContainsString('does not contain richer', $failed->last_error);

        $this->createPushSnapshot($device, $this->payload(), now()->addMinute());
        $verified = $service->recordFullSnapshotVerification($failed);

        $this->assertSame('full_snapshot_verified', $verified->status);
        $this->assertSame('full_snapshot', $verified->script_mode);
        $this->assertNotNull($verified->full_snapshot_verified_at);
    }

    public function test_field_trial_command_is_local_only_and_hides_secrets(): void
    {
        URL::forceRootUrl('https://push.example.com');
        URL::forceScheme('https');
        [, , $device] = $this->network();
        $hash = $this->enablePush($device, 'macho_field_command_secret');

        Artisan::call('macho:field-trial-readiness', ['mikrotikDevice' => $device->id]);

        $output = Artisan::output();

        $this->assertStringContainsString('Push monitoring field trial readiness:', $output);
        $this->assertStringContainsString('no MikroTik gateway was contacted', $output);
        $this->assertStringNotContainsString('macho_field_command_secret', $output);
        $this->assertStringNotContainsString($hash, $output);
        $this->assertDatabaseHas('push_monitoring_field_trials', [
            'mikrotik_device_id' => $device->id,
        ]);
    }

    public function test_field_trial_json_command_outputs_safe_structured_status(): void
    {
        URL::forceRootUrl('https://push.example.com');
        URL::forceScheme('https');
        [, , $device] = $this->network();
        $hash = $this->enablePush($device, 'macho_json_secret');

        Artisan::call('macho:field-trial-readiness', [
            'mikrotikDevice' => $device->id,
            '--json' => true,
        ]);

        $output = Artisan::output();
        $decoded = json_decode($output, true);

        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['local_only']);
        $this->assertArrayHasKey('checklist', $decoded);
        $this->assertArrayHasKey('snapshot_quality', $decoded);
        $this->assertStringNotContainsString('macho_json_secret', $output);
        $this->assertStringNotContainsString($hash, $output);
    }

    public function test_rollback_and_completed_actions_only_update_local_field_trial(): void
    {
        [$user, $site, $device] = $this->network();

        $this->actingAs($user)
            ->patch(route('mikrotik-devices.push-field-trial.update', [$site, $device]), [
                'trial_action' => 'rollback',
                'notes' => 'Stopped before scheduler install.',
            ])
            ->assertRedirect(route('sites.show', $site));

        $trial = PushMonitoringFieldTrial::where('mikrotik_device_id', $device->id)->latest()->first();
        $this->assertSame('rolled_back', $trial->status);
        $this->assertNotNull($trial->rolled_back_at);
        $this->assertSame('Stopped before scheduler install.', $trial->notes);
        $this->assertDatabaseCount('mikrotik_push_snapshots', 0);

        $this->actingAs($user)
            ->patch(route('mikrotik-devices.push-field-trial.update', [$site, $device]), [
                'trial_action' => 'complete',
            ])
            ->assertRedirect(route('sites.show', $site));

        $this->assertSame('completed', $trial->fresh()->status);
        $this->assertNotNull($trial->fresh()->completed_at);
        $this->assertDatabaseCount('mikrotik_push_snapshots', 0);
    }

    public function test_other_account_cannot_manage_push_token(): void
    {
        [$user, $site, $device] = $this->network();
        [$otherUser] = $this->network('OtherCo');

        $this->actingAs($otherUser)
            ->patch(route('mikrotik-devices.push-monitoring.update', [$site, $device]), [
                'push_action' => 'enable',
            ])
            ->assertNotFound();

        $this->assertFalse($device->fresh()->push_enabled);
        $this->assertNull($device->fresh()->push_token_hash);
    }

    private function network(string $company = 'TestCo'): array
    {
        $account = Account::create([
            'company_name' => $company,
            'status' => 'trial',
        ]);

        $user = User::factory()->create([
            'account_id' => $account->id,
            'role' => 'owner',
            'email_verified_at' => now(),
        ]);

        $site = Site::create([
            'account_id' => $account->id,
            'name' => $company . ' Site',
        ]);

        $device = MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => $company . ' Gateway',
            'host' => '10.10.0.1',
            'ssh_port' => 22,
            'username' => 'macho_read',
            'connection_type' => 'ssh',
            'status' => 'online',
        ]);

        return [$user, $site, $device];
    }

    private function enablePush(MikrotikDevice $device, string $token = 'macho_test_token'): string
    {
        $hash = Hash::make($token);

        $device->update([
            'push_enabled' => true,
            'push_token_hash' => $hash,
            'push_token_last_rotated_at' => now(),
        ]);

        return $hash;
    }

    private function createPushSnapshot(MikrotikDevice $device, array $payload, $receivedAt): MikrotikPushSnapshot
    {
        $snapshot = MikrotikPushSnapshot::create([
            'account_id' => $device->account_id,
            'site_id' => $device->site_id,
            'mikrotik_device_id' => $device->id,
            'payload_json' => $payload,
            'identity' => $payload['identity'] ?? null,
            'routeros_version' => $payload['routeros_version'] ?? null,
            'model' => $payload['model'] ?? null,
            'cpu_load' => $payload['cpu_load'] ?? null,
            'free_memory' => $payload['free_memory'] ?? null,
            'total_memory' => $payload['total_memory'] ?? null,
            'captured_at' => $payload['captured_at'] ?? null,
            'source_ip' => '203.0.113.10',
            'received_at' => $receivedAt,
            'processed_at' => $receivedAt,
            'status' => 'processed',
            'observations_touched' => empty($payload['bridge_hosts']) && empty($payload['arp_entries']) && empty($payload['dhcp_leases']) ? 0 : 1,
        ]);

        $device->update([
            'last_push_seen_at' => $receivedAt,
            'last_push_ip' => '203.0.113.10',
        ]);

        return $snapshot;
    }

    private function heartbeatPayload(): array
    {
        return array_replace($this->payload(), [
            'interfaces' => [],
            'bridge_hosts' => [],
            'arp_entries' => [],
            'dhcp_leases' => [],
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'identity' => 'MAKARIOS-MUKONO',
            'routeros_version' => '7.23.1',
            'model' => 'RB951Ui-2HnD',
            'uptime' => '7h4m57s',
            'cpu_load' => 23,
            'free_memory' => 12345678,
            'total_memory' => 67108864,
            'interfaces' => [[
                'name' => 'ether3',
                'running' => true,
                'disabled' => false,
                'type' => 'ether',
            ]],
            'bridge_hosts' => [[
                'mac_address' => '58:B4:BB:F1:70:9C',
                'interface' => 'ether3',
                'bridge' => 'hotspot-bridge',
            ]],
            'arp_entries' => [[
                'mac_address' => '58:B4:BB:F1:70:9C',
                'ip_address' => '10.10.255.254',
                'interface' => 'hotspot-bridge',
            ]],
            'dhcp_leases' => [[
                'mac_address' => '58:B4:BB:F1:70:9C',
                'ip_address' => '10.10.255.254',
                'hostname' => 'EW1200-F1709C',
                'status' => 'bound',
            ]],
            'captured_at' => '2026-07-04T12:00:00Z',
        ], $overrides);
    }
}
