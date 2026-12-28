<?php

namespace Tests\Feature\Monitoring;

use App\Models\AuditLog;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteAndGatewayManagementTest extends TestCase
{
    use BuildsNetwork, RefreshDatabase;

    public function test_owner_can_edit_and_delete_a_site(): void
    {
        [$user, $account] = $this->owner();
        [$site, $device] = $this->network($account);
        $this->scan($device, ['AA:BB:CC:00:00:01']);
        $this->accessPoint($device, 'AA:BB:CC:00:00:01');

        $this->actingAs($user)->get(route('sites.edit', $site))->assertOk()->assertSee('Delete Site');
        $this->patch(route('sites.update', $site), ['name' => 'Renamed', 'location' => 'Jinja', 'status' => 'inactive'])
            ->assertRedirect(route('sites.show', $site));
        $this->assertSame('Renamed', $site->fresh()->name);
        $this->assertDatabaseHas('audit_logs', ['action' => 'site.updated', 'account_id' => $account->id]);

        $this->delete(route('sites.destroy', $site))->assertRedirect(route('sites.index'));
        foreach (['sites', 'mikrotik_devices', 'scan_results', 'detected_devices', 'access_points'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseHas('audit_logs', ['action' => 'site.deleted', 'account_id' => $account->id]);
    }

    public function test_owner_can_edit_and_delete_a_gateway(): void
    {
        [$user, $account] = $this->owner();
        [$site, $device] = $this->network($account);
        $this->scan($device, ['AA:BB:CC:00:00:01']);
        $input = $device->only(['name', 'host', 'ssh_port', 'username', 'connection_type']);

        $this->actingAs($user)->get(route('mikrotik-devices.edit', [$site, $device]))
            ->assertOk()
            ->assertDontSee('gateway-secret');

        $this->patch(route('mikrotik-devices.update', [$site, $device]), ['name' => 'Edge'] + $input)
            ->assertRedirect(route('sites.show', $site));
        $this->assertSame('Edge', $device->fresh()->name);
        $this->assertSame('gateway-secret', $device->fresh()->encrypted_password);

        $device->forceFill(['ssh_host_key' => 'pinned'])->save();
        $moved = ['host' => '8.8.8.8'] + $input;
        $this->patch(route('mikrotik-devices.update', [$site, $device]), $moved)->assertSessionHasErrors('password');
        $this->assertSame('8.8.4.4', $device->fresh()->host);

        $this->patch(route('mikrotik-devices.update', [$site, $device]), $moved + ['password' => 'new-secret'])
            ->assertSessionHasNoErrors();
        $fresh = $device->fresh();
        $this->assertSame('new-secret', $fresh->encrypted_password);
        $this->assertNull($fresh->ssh_host_key);
        $this->assertSame('pending', $fresh->status);

        $this->delete(route('mikrotik-devices.destroy', [$site, $device]))->assertRedirect(route('sites.show', $site));
        $this->assertDatabaseCount('mikrotik_devices', 0);
        $this->assertDatabaseCount('scan_results', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'router.deleted']);
    }

    public function test_other_accounts_and_lower_roles_cannot_change_sites_or_gateways(): void
    {
        [, $account] = $this->owner();
        [$site, $device] = $this->network($account);
        [$stranger] = $this->owner();
        $technician = User::factory()->create(['account_id' => $account->id, 'role' => 'technician']);

        foreach ([$stranger, $technician] as $actor) {
            $this->actingAs($actor);
            $responses = [
                $this->get(route('sites.edit', $site)),
                $this->patch(route('sites.update', $site), ['name' => 'X', 'status' => 'active']),
                $this->delete(route('sites.destroy', $site)),
                $this->get(route('mikrotik-devices.edit', [$site, $device])),
                $this->patch(route('mikrotik-devices.update', [$site, $device]), []),
                $this->delete(route('mikrotik-devices.destroy', [$site, $device])),
            ];

            foreach ($responses as $response) {
                $this->assertContains($response->status(), $actor->is($stranger) ? [403, 404] : [403]);
            }
        }

        $this->assertDatabaseHas('sites', ['id' => $site->id, 'name' => 'Main Site']);
    }

    public function test_gateway_edits_enforce_endpoint_rules_and_are_audited(): void
    {
        [$user, $account] = $this->owner();
        [$site, $device] = $this->network($account);
        $input = $device->only(['name', 'host', 'ssh_port', 'username', 'connection_type']);
        $url = route('mikrotik-devices.update', [$site, $device]);

        $this->actingAs($user)->get(route('mikrotik-devices.edit', [$site, $device]))->assertSee('Allowed ports:');
        $this->patch($url, ['host' => '127.0.0.1', 'ssh_port' => 6379, 'password' => 'x'] + $input)
            ->assertSessionHasErrors(['host', 'ssh_port']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'router.updated']);

        $this->patch($url, ['name' => 'Edge', 'password' => 'new-secret'] + $input)->assertSessionHasNoErrors();
        $entry = AuditLog::query()->where('action', 'router.updated')->sole();
        $this->assertSame('Main Gateway', $entry->old_values['name']);
        $this->assertSame('[redacted]', $entry->new_values['encrypted_password']);
        $this->assertStringNotContainsString('new-secret', AuditLog::query()->get()->toJson());
    }

    public function test_deleting_sites_and_gateways_needs_password_confirmation(): void
    {
        [$user, $account] = $this->owner();
        [$site, $device] = $this->network($account);

        $this->actingAs($user)->withoutPasswordConfirmation()
            ->delete(route('mikrotik-devices.destroy', [$site, $device]))
            ->assertRedirect(route('password.confirm'));
        $this->delete(route('sites.destroy', $site))->assertRedirect(route('password.confirm'));

        $this->assertDatabaseCount('mikrotik_devices', 1);
        $this->assertDatabaseCount('sites', 1);
    }

    public function test_sites_and_gateways_with_subscribers_are_kept(): void
    {
        [$user, $account] = $this->owner();
        [$site, $device] = $this->network($account);
        Subscriber::factory()->create(['account_id' => $account->id, 'mikrotik_device_id' => $device->id]);

        $this->actingAs($user)->delete(route('mikrotik-devices.destroy', [$site, $device]))->assertSessionHas('error');
        $this->delete(route('sites.destroy', $site))->assertSessionHas('error');
        $this->assertDatabaseCount('mikrotik_devices', 1);
    }
}
