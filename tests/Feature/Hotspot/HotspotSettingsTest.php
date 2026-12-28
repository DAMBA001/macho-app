<?php

namespace Tests\Feature\Hotspot;

use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\Subscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class HotspotSettingsTest extends TestCase
{
    use BuildsHotspot, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHotspot();
    }

    public function test_staff_page_lists_only_this_accounts_hotspot_routers(): void
    {
        [$account, $router] = $this->hotspotAccount();
        $disabled = $this->hotspotRouter($account, ['hotspot_enabled' => false]);
        [$rival, $foreign] = $this->hotspotAccount('Rival');
        $owner = $this->member($account);

        $this->actingAs($owner)->get(route('hotspot.index'))->assertOk()
            ->assertSee('https://wifi.example.com/captive/'.$account->slug.'/'.$router->id)
            ->assertSee('10.10.2.1')
            ->assertSee('id="hotspot-preview"', false)
            ->assertDontSee('/captive/'.$account->slug.'/'.$disabled->id)
            ->assertDontSee('/captive/'.$rival->slug.'/');

        $this->get(route('hotspot.login-page', $foreign->id))->assertNotFound();
        $this->get(route('hotspot.login-page', $disabled->id))->assertNotFound();
        $this->get(route('hotspot.preview', ['router' => $foreign->id]))->assertNotFound();
    }

    public function test_staff_page_explains_when_there_are_no_routers(): void
    {
        [$account, $router] = $this->hotspotAccount();
        $this->as($account, fn () => $router->routerConnection()->update(['hotspot_enabled' => false]));

        $this->actingAs($this->member($account))->get(route('hotspot.index'))->assertOk()->assertSee('No hotspot routers yet');
        $this->get(route('hotspot.preview'))->assertOk();
    }

    public function test_every_staff_route_needs_workspace_manage(): void
    {
        [$account, $router] = $this->hotspotAccount();

        $routes = collect(Route::getRoutes())->filter(fn ($route) => str_starts_with((string) $route->getName(), 'hotspot.'));
        $this->assertNotEmpty($routes);
        foreach ($routes as $route) {
            $this->assertContains('can:workspace.manage', $route->gatherMiddleware());
        }

        $this->get(route('hotspot.index'))->assertRedirect(route('login'));

        $this->actingAs($this->member($account, 'support'));
        $this->get(route('hotspot.index'))->assertForbidden();
        $this->patch(route('hotspot.update'), ['username_prefix' => 'x'])->assertForbidden();
        $this->get(route('hotspot.preview'))->assertForbidden();
        $this->get(route('hotspot.logo'))->assertForbidden();
        $this->get(route('hotspot.login-page', $router->id))->assertForbidden();

        $this->actingAs($this->member($account, 'admin'))->get(route('hotspot.index'))->assertOk();
    }

    public function test_username_prefix_is_saved_alongside_other_settings(): void
    {
        [$account, $router] = $this->hotspotAccount('Acme', ['settings' => ['reminder_hours' => 6, 'hotspot' => ['other' => true]]]);
        [$rival] = $this->hotspotAccount('Rival');
        $package = $this->package($account);

        $this->actingAs($this->member($account));
        foreach (['has space', 'bad!', 'slash/', str_repeat('a', 17), ['array']] as $prefix) {
            $this->patch(route('hotspot.update'), ['username_prefix' => $prefix])->assertSessionHasErrors('username_prefix');
        }

        $this->patch(route('hotspot.update'), ['username_prefix' => 'Net.1_@+-'])->assertRedirect(route('hotspot.index'))->assertSessionHasNoErrors();

        $account->refresh();
        $this->assertSame('Net.1_@+-', $account->setting('hotspot.username_prefix'));
        $this->assertTrue($account->setting('hotspot.other'));
        $this->assertSame(6, $account->setting('reminder_hours'));
        $this->assertNull($rival->fresh()->setting('hotspot.username_prefix'));
        $this->assertTrue($this->as($account, fn () => AuditLog::query()->where('action', 'hotspot.settings.updated')->exists()));

        $this->newBrowser();
        $this->post($this->portal($account, $router, 'purchase'), ['package_id' => $package->id, 'phone' => '0700123456'])->assertSessionHasNoErrors();
        $this->assertStringStartsWith('Net.1_@+-', $this->as($account, fn () => Subscriber::query()->sole())->username);
    }

    public function test_an_empty_prefix_is_kept(): void
    {
        [$account] = $this->hotspotAccount();

        $this->actingAs($this->member($account))->patch(route('hotspot.update'), ['username_prefix' => ''])->assertSessionHasNoErrors();
        $this->assertSame('', $account->fresh()->setting('hotspot.username_prefix'));
        $this->get(route('hotspot.index'))->assertViewHas('prefix', '');
    }

    public function test_preview_renders_the_portal_without_live_forms(): void
    {
        [$account, $router] = $this->hotspotAccount('Acme', ['brand_name' => 'Preview Net']);
        $this->package($account, ['name' => 'Hour Pass']);

        $response = $this->actingAs($this->member($account))->get(route('hotspot.preview', ['router' => $router->id]))->assertOk()
            ->assertSee('Preview Net')
            ->assertSee('Hour Pass')
            ->assertSee('<fieldset disabled', false)
            ->assertDontSee('name="_token"', false);

        $this->assertStringContainsString("frame-ancestors 'self'", (string) $response->headers->get('Content-Security-Policy'));
        $this->assertSame(0, $this->as($account, fn () => Payment::query()->count()));
    }

    public function test_login_page_forwards_router_values_to_the_portal(): void
    {
        [$account, $router] = $this->hotspotAccount('Acme', ['brand_name' => 'A $(mac) <b>']);

        $response = $this->actingAs($this->member($account))->get(route('hotspot.login-page', $router->id))->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('attachment; filename="login.html"', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('action="https://wifi.example.com/captive/'.$account->slug.'/'.$router->id.'"', $html);
        $this->assertStringContainsString('name="mac" value="$(mac)"', $html);
        $this->assertStringContainsString('name="ip" value="$(ip)"', $html);
        $this->assertStringContainsString('name="link-login-only" value="$(link-login-only)"', $html);
        $this->assertStringContainsString('$(if error)', $html);
        $this->assertStringContainsString('A &#36;(mac) &lt;b&gt;', $html);
    }
}
