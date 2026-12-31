<?php

namespace Tests\Feature\Foundation;

use App\Enums\AuditSource;
use App\Models\AuditLog;
use App\Models\Chain;
use App\Models\ChainNode;
use App\Models\DetectedDevice;
use App\Models\Event;
use App\Models\User;
use App\Services\Foundation\ActionAuditRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ActionAuditTest extends TestCase
{
    use CreatesMonitoringAccount, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mikrotik.scanner_mode' => 'mock']);
    }

    public function test_every_audited_route_exists(): void
    {
        foreach (array_keys(ActionAuditRecorder::ACTIONS) as $route) {
            $this->assertTrue(Route::has($route), $route);
        }
    }

    public function test_staff_changes_record_before_and_after_values(): void
    {
        [$owner, $account] = $this->monitoringAccount();
        $this->actingAs($owner);

        $this->post(route('team.store'), [
            'name' => 'Amina', 'email' => 'amina@example.com', 'role' => 'viewer', 'password' => 'temporary-password',
        ])->assertRedirect();
        $member = User::query()->where('email', 'amina@example.com')->sole();
        $this->assertTrue($member->hasVerifiedEmail());

        $created = $this->entry('staff.created');
        $this->assertSame($account->id, $created->account_id);
        $this->assertSame($owner->id, $created->user_id);
        $this->assertSame(AuditSource::User, $created->source);
        $this->assertSame($member->id, $created->subject_id);
        $this->assertSame('viewer', $created->new_values['role']);
        $this->assertSame('[redacted]', $created->new_values['password']);

        $this->patch(route('team.update', $member), ['role' => 'support'])->assertRedirect();
        $changed = $this->entry('staff.role_changed');
        $this->assertSame(['role' => 'viewer'], $changed->old_values);
        $this->assertSame(['role' => 'support'], $changed->new_values);

        $this->delete(route('team.destroy', $member))->assertRedirect();
        $this->assertSame('amina@example.com', $this->entry('staff.removed')->old_values['email']);
    }

    public function test_router_actions_are_audited_without_secrets(): void
    {
        [$owner, , $site, $device] = $this->monitoringAccount();
        $this->actingAs($owner);

        $this->post(route('sites.store'), ['name' => 'Second Site'])->assertRedirect();
        $this->assertSame('Second Site', $this->entry('site.created')->new_values['name']);

        $this->post(route('mikrotik-devices.store', $site), [
            'name' => 'Edge', 'host' => '8.8.4.4', 'ssh_port' => 22, 'username' => 'ops',
            'password' => 'router-secret', 'connection_type' => 'ssh',
        ])->assertRedirect();
        $this->assertSame('[redacted]', $this->entry('router.created')->new_values['encrypted_password']);

        $args = [$site, $device];
        $this->post(route('mikrotik-devices.test', $args))->assertRedirect();
        $this->assertSame('succeeded', $this->entry('router.connection_tested')->context['outcome']);

        $this->post(route('mikrotik-devices.free-scan', $args))->assertRedirect();
        $this->assertNotEmpty($this->entry('router.scanned')->context['scan_result_id']);

        $this->patch(route('mikrotik-devices.monitoring.update', $args), ['monitoring_action' => 'enable'])->assertRedirect();
        $this->assertTrue($this->entry('router.monitoring_updated')->new_values['monitoring_enabled']);

        $this->patch(route('mikrotik-devices.pull-monitoring.update', $args), ['pull_action' => 'enable'])->assertRedirect();
        $this->assertSame('enable', $this->entry('router.pull_monitoring_updated')->context['pull_action']);

        $this->patch(route('mikrotik-devices.push-monitoring.update', $args), ['push_action' => 'enable'])->assertRedirect();
        $this->assertSame('[redacted]', $this->entry('router.push_monitoring_updated')->new_values['push_token_hash']);

        $this->patch(route('mikrotik-devices.push-field-trial.update', $args), ['trial_action' => 'notes', 'notes' => 'Ready'])->assertRedirect();
        $this->assertSame('Ready', $this->entry('push_field_trial.updated')->new_values['notes']);

        $this->patch(route('sites.fault-notification-rule.update', $site), [
            'enabled' => 1, 'min_severity' => 'high', 'cooldown_minutes' => 15,
        ])->assertRedirect();
        $this->assertSame('high', $this->entry('fault_notification_rule.saved')->new_values['min_severity']);

        $this->assertStringNotContainsString('router-secret', AuditLog::query()->get()->toJson());
    }

    public function test_network_actions_and_exports_are_audited(): void
    {
        [$owner, $account, $site, $device] = $this->monitoringAccount();
        $ap = $this->accessPoint($device);
        $this->actingAs($owner);

        $this->post(route('mikrotik-devices.free-scan', [$site, $device]));
        [$first, $second] = DetectedDevice::query()->limit(2)->get()->all();

        $this->post(route('detected-devices.confirm-ap', $first), ['name' => 'Confirmed'])->assertRedirect();
        $this->assertSame($first->id, $this->entry('access_point.confirmed')->context['detected_device_id']);

        $this->post(route('detected-devices.ignore', $second))->assertRedirect();
        $this->assertTrue($this->entry('detected_device.ignored')->new_values['ignored']);

        $this->patch(route('access-points.update', $ap), ['name' => 'Renamed', 'status' => 'online'])->assertRedirect();
        $this->assertSame('Pole AP', $this->entry('access_point.updated')->old_values['name']);

        $chainData = ['name' => 'Chain', 'site_id' => $site->id, 'mikrotik_device_id' => $device->id, 'status' => 'active'];
        $this->post(route('chains.store'), $chainData)->assertRedirect();
        $chain = Chain::query()->sole();
        $this->entry('chain.created');

        $this->patch(route('chains.update', $chain), ['name' => 'Chain 2'] + $chainData)->assertRedirect();
        $this->assertSame('Chain 2', $this->entry('chain.updated')->new_values['name']);

        $this->post(route('chains.nodes.store', $chain), ['access_point_id' => $ap->id])->assertRedirect();
        $this->entry('chain.node_added');

        $this->post(route('chains.fault-check', $chain))->assertRedirect();
        $this->assertSame($chain->id, $this->entry('chain.fault_checked')->subject_id);

        $this->delete(route('chains.nodes.destroy', [$chain, ChainNode::query()->sole()]))->assertRedirect();
        $this->assertSame($ap->id, $this->entry('chain.node_removed')->old_values['access_point_id']);

        $alert = Event::query()->create([
            'account_id' => $account->id, 'site_id' => $site->id, 'event_type' => 'test',
            'severity' => 'warning', 'is_alert' => true, 'title' => 'Alert', 'message' => 'x',
        ]);
        $this->post(route('alerts.read', $alert))->assertRedirect();
        $this->entry('alert.read');
        $this->post(route('alerts.read-all'))->assertRedirect();
        $this->entry('alert.all_read');

        foreach (['access-points', 'scans', 'faults'] as $report) {
            $this->get(route("reports.$report.csv"))->assertOk();
        }
        $this->assertSame(3, AuditLog::query()->where('action', 'report.exported')->count());
    }

    public function test_rejected_actions_are_not_audited(): void
    {
        [$owner, $account, $site] = $this->monitoringAccount();

        $this->actingAs($this->member($account, 'viewer'))->post(route('sites.store'), ['name' => 'No'])->assertForbidden();
        $this->actingAs($owner)->post(route('sites.store'), [])->assertSessionHasErrors('name');
        $this->actingAs($owner)->post(route('mikrotik-devices.store', $site), [])->assertSessionHasErrors();

        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_sign_in_and_profile_changes_are_audited(): void
    {
        [$owner, $account] = $this->monitoringAccount();
        $member = $this->member($account, 'viewer');

        $this->post(route('login'), ['email' => $member->email, 'password' => 'password'])->assertRedirect();
        $this->assertSame($member->id, $this->entry('auth.login')->user_id);

        $this->patch(route('profile.update'), ['name' => 'New Name', 'email' => $member->email])->assertRedirect();
        $this->assertSame('New Name', $this->entry('profile.updated')->new_values['name']);

        $this->put(route('password.update'), [
            'current_password' => 'password', 'password' => 'another-password', 'password_confirmation' => 'another-password',
        ])->assertRedirect();
        $this->assertSame('[redacted]', $this->entry('password.changed')->new_values['password']);

        $this->post(route('logout'))->assertRedirect();
        $this->actingAs($owner);
        $this->assertSame($member->id, $this->entry('auth.logout')->subject_id);

        $this->actingAs($member->fresh())->delete(route('profile.destroy'), ['password' => 'another-password'])->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($owner);
        $this->assertSame($member->id, $this->entry('profile.deleted')->subject_id);
    }

    public function test_background_work_is_not_audited_as_staff_actions(): void
    {
        [, , , $device] = $this->monitoringAccount();
        $device->update(['monitoring_enabled' => true, 'next_scheduled_scan_at' => now()->subMinute()]);

        $this->artisan('macho:run-monitoring-scans')->assertSuccessful();

        $this->assertDatabaseCount('scan_results', 1);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    private function entry(string $action): AuditLog
    {
        $entry = AuditLog::query()->where('action', $action)->first();
        $this->assertNotNull($entry, "Missing audit entry $action");

        return $entry;
    }
}
