<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Event;
use App\Models\FaultAlertDelivery;
use App\Models\FaultNotificationRule;
use App\Models\MikrotikDevice;
use App\Models\NetworkFaultEvent;
use App\Models\Site;
use App\Models\User;
use App\Services\FaultAlertService;
use App\Services\MikrotikScanParserService;
use App\Services\MikrotikScannerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BypassesTenancyOutsideRequests;
use Tests\TestCase;

class FaultAlertNotificationTest extends TestCase
{
    use BypassesTenancyOutsideRequests, RefreshDatabase;

    public function test_high_severity_fault_creates_default_in_app_alert_delivery(): void
    {
        [, , , $gateway] = $this->network();
        $fault = $this->fault($gateway, [
            'severity' => 'high',
            'suspected_scope' => 'downstream_chain',
            'title' => 'Several stable devices disappeared behind ether3',
        ]);

        $deliveries = app(FaultAlertService::class)->evaluate($fault);

        $this->assertCount(1, $deliveries);
        $this->assertDatabaseHas('fault_alert_deliveries', [
            'network_fault_event_id' => $fault->id,
            'status' => 'sent',
            'channel' => 'in_app',
            'severity' => 'high',
        ]);
        $this->assertDatabaseHas('events', [
            'account_id' => $fault->account_id,
            'event_type' => 'network_fault_event',
            'severity' => 'warning',
            'is_alert' => true,
            'related_type' => 'NetworkFaultEvent',
            'related_id' => $fault->id,
        ]);
    }

    public function test_low_client_churn_does_not_notify_by_default(): void
    {
        [, , , $gateway] = $this->network();
        $fault = $this->fault($gateway, [
            'severity' => 'low',
            'suspected_scope' => 'client_churn',
            'fault_type' => 'client_churn',
        ]);

        $deliveries = app(FaultAlertService::class)->evaluate($fault);

        $this->assertCount(0, $deliveries);
        $this->assertDatabaseCount('fault_alert_deliveries', 0);
        $this->assertDatabaseCount('events', 0);
    }

    public function test_min_severity_rule_is_respected(): void
    {
        [, $account, $site, $gateway] = $this->network();
        $this->rule($account, $site, [
            'min_severity' => 'critical',
        ]);
        $fault = $this->fault($gateway, [
            'severity' => 'high',
            'suspected_scope' => 'gateway',
        ]);

        $deliveries = app(FaultAlertService::class)->evaluate($fault);

        $this->assertCount(0, $deliveries);
        $this->assertDatabaseCount('fault_alert_deliveries', 0);
    }

    public function test_disabled_rule_does_not_notify(): void
    {
        [, $account, $site, $gateway] = $this->network();
        $this->rule($account, $site, [
            'enabled' => false,
        ]);
        $fault = $this->fault($gateway, [
            'severity' => 'critical',
            'suspected_scope' => 'gateway',
        ]);

        app(FaultAlertService::class)->evaluate($fault);

        $this->assertDatabaseCount('fault_alert_deliveries', 0);
        $this->assertDatabaseCount('events', 0);
    }

    public function test_cooldown_suppresses_duplicate_alert(): void
    {
        [, $account, $site, $gateway] = $this->network();
        $this->rule($account, $site, [
            'cooldown_minutes' => 60,
        ]);
        $fault = $this->fault($gateway, [
            'severity' => 'high',
            'suspected_scope' => 'uplink',
        ]);

        app(FaultAlertService::class)->evaluate($fault);
        app(FaultAlertService::class)->evaluate($fault);

        $this->assertDatabaseHas('fault_alert_deliveries', [
            'network_fault_event_id' => $fault->id,
            'status' => 'sent',
            'channel' => 'in_app',
        ]);
        $this->assertDatabaseHas('fault_alert_deliveries', [
            'network_fault_event_id' => $fault->id,
            'status' => 'suppressed',
            'suppression_reason' => 'cooldown_active',
        ]);
        $this->assertSame(1, Event::where('event_type', 'network_fault_event')->count());
    }

    public function test_resolved_fault_alert_respects_notify_resolved_setting(): void
    {
        [, $account, $site, $gateway] = $this->network();
        $this->rule($account, $site, [
            'notify_resolved' => true,
        ]);
        $fault = $this->fault($gateway, [
            'status' => 'resolved',
            'severity' => 'medium',
            'suspected_scope' => 'ap_or_cpe',
            'resolved_at' => now(),
        ]);

        app(FaultAlertService::class)->evaluate($fault);

        $this->assertDatabaseHas('fault_alert_deliveries', [
            'network_fault_event_id' => $fault->id,
            'delivery_type' => 'fault_resolved',
            'status' => 'sent',
            'channel' => 'in_app',
        ]);
        $this->assertDatabaseHas('events', [
            'event_type' => 'network_fault_resolved',
            'related_id' => $fault->id,
        ]);

        FaultAlertDelivery::query()->delete();
        Event::query()->delete();
        FaultNotificationRule::query()->delete();
        $this->rule($account, $site, [
            'notify_resolved' => false,
        ]);

        app(FaultAlertService::class)->evaluate($fault);

        $this->assertDatabaseCount('fault_alert_deliveries', 0);
        $this->assertDatabaseCount('events', 0);
    }

    public function test_evaluate_command_uses_stored_fault_event_without_contacting_scanner(): void
    {
        app()->bind(MikrotikScannerService::class, function () {
            return new class(app(MikrotikScanParserService::class)) extends MikrotikScannerService {
                public function scanForAps(MikrotikDevice $device): array
                {
                    throw new \RuntimeException('Scanner should not be contacted by fault alert evaluation.');
                }
            };
        });

        [, , , $gateway] = $this->network();
        $fault = $this->fault($gateway, [
            'severity' => 'critical',
            'suspected_scope' => 'gateway',
        ]);

        $this->artisan('macho:evaluate-fault-alerts', ['networkFaultEvent' => $fault->id])
            ->expectsOutput('Fault alert evaluation complete.')
            ->expectsOutput('network_fault_event_id: ' . $fault->id)
            ->expectsOutputToContain('Stored-data alert evaluation only')
            ->assertExitCode(0);

        $this->assertDatabaseHas('fault_alert_deliveries', [
            'network_fault_event_id' => $fault->id,
            'status' => 'sent',
        ]);
    }

    public function test_secret_like_values_are_redacted_from_alert_message_and_metadata(): void
    {
        [, , , $gateway] = $this->network();
        $fault = $this->fault($gateway, [
            'severity' => 'critical',
            'suspected_scope' => 'gateway',
            'summary' => 'Auth failed with password=super-secret token=raw-token.',
            'recommendation' => 'Check credentials.',
        ]);

        $delivery = app(FaultAlertService::class)->evaluate($fault)->first();

        $this->assertStringNotContainsString('super-secret', $delivery->message);
        $this->assertStringNotContainsString('raw-token', $delivery->message);
        $this->assertStringNotContainsString('super-secret', json_encode($delivery->metadata_json));
        $this->assertStringNotContainsString('raw-token', $delivery->event->message);
    }

    public function test_site_page_shows_alert_history(): void
    {
        [$user, , $site, $gateway] = $this->network();
        $fault = $this->fault($gateway, [
            'severity' => 'high',
            'suspected_scope' => 'gateway',
            'title' => 'Gateway is not reachable',
        ]);
        app(FaultAlertService::class)->evaluate($fault);

        $this->actingAs($user)
            ->get(route('sites.show', $site))
            ->assertOk()
            ->assertSee('Fault alerts')
            ->assertSee('Alert history')
            ->assertSee('Gateway is not reachable')
            ->assertSee('In-app');
    }

    public function test_rule_update_ui_works(): void
    {
        [$user, , $site] = $this->network();

        $this->actingAs($user)
            ->patch(route('sites.fault-notification-rule.update', $site), [
                'enabled' => '1',
                'min_severity' => 'high',
                'cooldown_minutes' => 45,
                'notify_resolved' => '1',
                'channels' => ['in_app', 'email_placeholder'],
                'scopes' => ['gateway', 'uplink'],
            ])
            ->assertRedirect(route('sites.show', $site))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('fault_notification_rules', [
            'account_id' => $user->account_id,
            'site_id' => $site->id,
            'enabled' => true,
            'min_severity' => 'high',
            'cooldown_minutes' => 45,
        ]);
        $rule = FaultNotificationRule::firstOrFail();
        $this->assertSame(['in_app', 'email_placeholder'], $rule->channels_json);
        $this->assertSame(['gateway', 'uplink'], $rule->scopes_json);
    }

    public function test_placeholder_channels_do_not_send_real_external_notifications(): void
    {
        Mail::fake();
        [, $account, $site, $gateway] = $this->network();
        $this->rule($account, $site, [
            'channels_json' => ['email_placeholder', 'sms_placeholder', 'webhook_placeholder'],
        ]);
        $fault = $this->fault($gateway, [
            'severity' => 'critical',
            'suspected_scope' => 'gateway',
        ]);

        app(FaultAlertService::class)->evaluate($fault);

        $this->assertDatabaseCount('events', 0);
        $this->assertDatabaseHas('fault_alert_deliveries', [
            'channel' => 'email_placeholder',
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('fault_alert_deliveries', [
            'channel' => 'sms_placeholder',
            'status' => 'pending',
        ]);
        Mail::assertNothingSent();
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
            'status' => 'active',
        ]);

        $gateway = MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => $company . ' Gateway',
            'host' => '10.10.0.1',
            'ssh_port' => 22,
            'username' => 'macho_read',
            'connection_type' => 'ssh',
            'status' => 'online',
        ]);

        return [$user, $account, $site, $gateway];
    }

    private function fault(MikrotikDevice $gateway, array $overrides = []): NetworkFaultEvent
    {
        return NetworkFaultEvent::create(array_merge([
            'account_id' => $gateway->account_id,
            'site_id' => $gateway->site_id,
            'mikrotik_device_id' => $gateway->id,
            'status' => 'open',
            'severity' => 'high',
            'fault_type' => 'gateway_unreachable',
            'suspected_scope' => 'gateway',
            'title' => 'Gateway is not reachable',
            'summary' => 'Gateway reachability failed in stored evidence.',
            'recommendation' => 'Check router power, WAN/uplink, reachability, and credentials before checking downstream APs.',
            'affected_observation_count' => 0,
            'first_detected_at' => now(),
            'last_detected_at' => now(),
        ], $overrides));
    }

    private function rule(Account $account, Site $site, array $overrides = []): FaultNotificationRule
    {
        return FaultNotificationRule::create(array_merge([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => null,
            'name' => 'Site rule',
            'enabled' => true,
            'min_severity' => 'medium',
            'scopes_json' => ['gateway', 'uplink', 'downstream_chain', 'ap_or_cpe'],
            'channels_json' => ['in_app'],
            'cooldown_minutes' => 30,
            'notify_resolved' => true,
        ], $overrides));
    }
}
