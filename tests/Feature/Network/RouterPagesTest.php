<?php

namespace Tests\Feature\Network;

use App\Enums\RouterConnectionStatus;
use App\Enums\RouterMode;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\MikrotikDevice;
use App\Models\Plan;
use App\Models\RouterConnection;
use App\Models\Site;
use App\Models\Subscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RouterPagesTest extends TestCase
{
    use BuildsRouters, RefreshDatabase;

    public function test_list_and_detail_show_status_and_identity(): void
    {
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $this->connect($router);

        $this->actingAs($owner)->get('/routers')
            ->assertOk()
            ->assertSee('Acme Router')
            ->assertSee('FakeRouter'.$router->id)
            ->assertSee('Online');

        $this->get(route('routers.show', $router))
            ->assertOk()
            ->assertSee('FakeRouter'.$router->id)
            ->assertSee('10.200.0.2')
            ->assertSee('Configure services');
    }

    public function test_the_only_router_of_a_package_is_kept(): void
    {
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $this->connect($router);
        \App\Models\Package::factory()->create()->routers()->attach($router->id);

        $this->actingAs($owner)->delete(route('routers.destroy', $router))->assertSessionHas('error');
        $this->assertDatabaseHas('router_connections', ['mikrotik_device_id' => $router->id]);
    }

    public function test_secrets_are_never_rendered(): void
    {
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router);

        $this->actingAs($owner)->get(route('routers.show', $router))
            ->assertOk()
            ->assertDontSee($connection->api_password)
            ->assertDontSee($connection->radius_secret)
            ->assertDontSee($connection->api_username);
    }

    public function test_staff_can_add_a_router(): void
    {
        [$owner, $account, $site] = $this->isp();

        $this->actingAs($owner)->post(route('routers.store'), [
            'name' => 'Tower',
            'site_id' => $site->id,
            'host' => '8.8.4.4',
            'ssh_port' => 22,
        ])->assertRedirect();

        $this->tenant($account);
        $router = MikrotikDevice::query()->where('name', 'Tower')->firstOrFail();
        $this->assertSame($site->id, $router->site_id);
        $this->assertTrue(AuditLog::query()->where('action', 'router.created')->exists());
    }

    public function test_first_router_creates_a_default_site(): void
    {
        $account = Account::query()->create(['company_name' => 'New', 'status' => 'trial']);
        $owner = $this->staff($account, 'owner');

        $this->actingAs($owner)->get(route('routers.index'))->assertOk()->assertSee('No routers yet');

        $this->post(route('routers.store'), ['name' => 'First', 'host' => '8.8.4.4', 'ssh_port' => 22])->assertRedirect();

        $this->tenant($account);
        $this->assertSame('Main site', Site::query()->sole()->name);
        $this->assertSame(1, MikrotikDevice::query()->count());
    }

    public function test_adding_a_router_validates_endpoint_site_and_plan_limit(): void
    {
        [$owner, $account, $site] = $this->isp();
        [, , $otherSite] = $this->isp('Other');

        $this->actingAs($owner)->post(route('routers.store'), [
            'name' => 'Bad',
            'site_id' => $otherSite->id,
            'host' => '192.168.88.1',
            'ssh_port' => 80,
        ])->assertSessionHasErrors(['site_id', 'host', 'ssh_port']);

        Plan::query()->where('slug', 'test_unlimited')->update(['max_mikrotiks' => 1]);

        $this->post(route('routers.store'), [
            'name' => 'Extra',
            'site_id' => $site->id,
            'host' => '8.8.4.4',
            'ssh_port' => 22,
        ])->assertSessionHas('error');

        $this->tenant($account);
        $this->assertSame(1, MikrotikDevice::query()->count());
    }

    public function test_permissions_guard_every_route(): void
    {
        [, $account, $site, $router] = $this->isp();
        $finance = $this->staff($account, 'finance');
        $viewer = $this->staff($account, 'viewer');
        $technician = $this->staff($account, 'technician');
        $this->tenant($account);
        $this->connect($router);

        $this->actingAs($finance)->get(route('routers.index'))->assertForbidden();
        $this->get(route('routers.show', $router))->assertForbidden();

        $this->actingAs($viewer)->get(route('routers.index'))->assertOk()->assertDontSee('Add router');
        $this->get(route('routers.show', $router))->assertOk()->assertDontSee('Check connection');
        $this->post(route('routers.check', $router))->assertForbidden();

        $this->actingAs($technician)->post(route('routers.check', $router))->assertSessionHas('success');

        foreach ([
            ['post', route('routers.store'), ['name' => 'X', 'site_id' => $site->id, 'host' => '8.8.4.4', 'ssh_port' => 22]],
            ['patch', route('routers.update', $router), ['name' => 'X']],
            ['delete', route('routers.destroy', $router), []],
            ['post', route('routers.setup', $router), []],
            ['patch', route('routers.mode', $router), ['mode' => 'read_only']],
            ['post', route('routers.services', $router), ['services' => ['pppoe'], 'ports' => 'ether2']],
            ['delete', route('routers.release', $router), []],
        ] as [$method, $url, $data]) {
            $this->{$method}($url, $data)->assertForbidden();
        }
    }

    public function test_other_accounts_routers_are_hidden(): void
    {
        [$owner, $account] = $this->isp();
        [, $other, , $foreign] = $this->isp('Other');
        $this->tenant($other);
        $this->connect($foreign);
        $this->tenant($account);

        $this->actingAs($owner)->get(route('routers.index'))->assertOk()->assertDontSee('Other Router');

        foreach ([
            ['get', 'routers.show'], ['patch', 'routers.update'], ['delete', 'routers.destroy'],
            ['post', 'routers.setup'], ['patch', 'routers.mode'], ['post', 'routers.check'],
            ['post', 'routers.services'], ['delete', 'routers.release'],
        ] as [$method, $name]) {
            $this->{$method}(route($name, $foreign->id))->assertNotFound();
        }

        $this->tenant($other);
        $this->assertSame(1, RouterConnection::query()->count());
    }

    public function test_sensitive_actions_require_password_confirmation(): void
    {
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $this->connect($router, RouterMode::ReadOnly);

        foreach ([
            ['post', 'routers.setup', []],
            ['patch', 'routers.mode', ['mode' => 'managed']],
            ['post', 'routers.services', ['services' => ['pppoe'], 'ports' => 'ether2']],
            ['delete', 'routers.release', []],
            ['delete', 'routers.destroy', []],
        ] as [$method, $name, $data]) {
            $this->actingAs($owner)->withoutPasswordConfirmation()
                ->from(route('routers.show', $router))
                ->{$method}(route($name, $router), $data)
                ->assertRedirect(route('password.confirm'));
        }

        $connection = RouterConnection::query()->sole();
        $this->assertSame(RouterMode::ReadOnly, $connection->mode);
        $this->assertSame(RouterConnectionStatus::Online, $connection->status);
    }

    public function test_setup_flow_from_the_detail_page(): void
    {
        [$owner, $account, , $router] = $this->isp();

        $this->actingAs($owner)->post(route('routers.setup', $router), ['mode' => 'managed'])
            ->assertRedirect(route('routers.show', $router));
        $response = $this->get(route('routers.show', $router))
            ->assertOk()
            ->assertSee('Setup command');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $token = $this->tokenFrom($response->getContent());
        $this->get(route('router-setup.download', $token))->assertOk()->assertSee('write');

        $this->post(route('routers.check', $router))->assertSessionHas('success');

        $this->post(route('routers.services', $router), [
            'services' => ['pppoe', 'hotspot'],
            'ports' => 'ether2, ether3',
            'subnet' => '10.20.0.0/22',
        ])->assertSessionHas('success');

        $this->patch(route('routers.update', $router), ['name' => 'Renamed'])->assertSessionHas('success');
        $this->patch(route('routers.mode', $router), ['mode' => 'read_only'])->assertSessionHas('success');

        $this->tenant($account);
        $connection = RouterConnection::query()->sole();
        $this->assertTrue($connection->pppoe_enabled);
        $this->assertTrue($connection->hotspot_enabled);
        $this->assertSame(['ether2', 'ether3'], $connection->service_ports);
        $this->assertSame(RouterMode::ReadOnly, $connection->mode);
        $this->assertSame('Renamed', $router->fresh()->name);

        $this->delete(route('routers.release', $router))->assertSessionHas('success');
        $this->assertSame(0, RouterConnection::query()->count());
        $this->assertSame([], $this->peers()->peers);
    }

    public function test_deleting_a_router_releases_its_tunnel(): void
    {
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $this->connect($router);

        $this->actingAs($owner)->delete(route('routers.destroy', $router))->assertRedirect(route('routers.index'));

        $this->assertSame(0, MikrotikDevice::query()->count());
        $this->assertSame(0, RouterConnection::query()->count());
        $this->assertSame([], $this->peers()->peers);
        $this->assertTrue(AuditLog::query()->where('action', 'router.deleted')->exists());
    }

    public function test_router_with_subscribers_is_kept_connected(): void
    {
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $this->connect($router);
        Subscriber::factory()->create(['account_id' => $account->id, 'mikrotik_device_id' => $router->id]);

        $this->actingAs($owner)->delete(route('routers.destroy', $router))->assertSessionHas('error');

        $this->assertSame(1, RouterConnection::query()->count());
        $this->assertCount(1, $this->peers()->peers);
    }
}
