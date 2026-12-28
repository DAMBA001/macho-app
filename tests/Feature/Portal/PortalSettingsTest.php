<?php

namespace Tests\Feature\Portal;

use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PortalSettingsTest extends TestCase
{
    use BuildsPortal, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    public function test_staff_page_shows_this_workspaces_portal_link(): void
    {
        $rival = $this->workspace('Rival');

        $this->actingAs($this->member())->get(route('portal-settings.index'))->assertOk()
            ->assertSee('https://portal.example.com/portal/'.$this->account->slug)
            ->assertDontSee('/portal/'.$rival->slug)
            ->assertSee('1 PPPoE subscriber can sign in');
    }

    public function test_every_staff_route_needs_workspace_manage(): void
    {
        $routes = collect(Route::getRoutes())->filter(fn ($route) => str_starts_with((string) $route->getName(), 'portal-settings.'));
        $this->assertCount(2, $routes);
        foreach ($routes as $route) {
            $this->assertContains('can:workspace.manage', $route->gatherMiddleware());
        }
        $this->assertContains('reconfirm', Route::getRoutes()->getByName('portal-settings.update')->gatherMiddleware());

        $this->get(route('portal-settings.index'))->assertRedirect(route('login'));

        $this->actingAs($this->member('support'));
        $this->get(route('portal-settings.index'))->assertForbidden();
        $this->patch(route('portal-settings.update'), ['enabled' => '0'])->assertForbidden();
        $this->assertNull($this->account->fresh()->setting('portal.enabled'));

        $this->actingAs($this->member('admin'))->get(route('portal-settings.index'))->assertOk();
    }

    public function test_switching_the_portal_needs_a_confirmed_password(): void
    {
        $this->actingAs($this->member())->withoutPasswordConfirmation();
        $this->patch(route('portal-settings.update'), ['enabled' => '0'])->assertRedirect();
        $this->assertNull($this->account->fresh()->setting('portal.enabled'));
    }

    public function test_the_switch_is_saved_alongside_other_settings(): void
    {
        $this->account->forceFill(['settings' => ['reminder_hours' => 6, 'portal' => ['other' => true]]])->save();
        $rival = $this->workspace('Rival');
        $this->actingAs($this->member());

        $this->patch(route('portal-settings.update'), ['enabled' => 'maybe'])->assertSessionHasErrors('enabled');
        $this->patch(route('portal-settings.update'), ['enabled' => '0', 'account_id' => $rival->id])
            ->assertRedirect(route('portal-settings.index'));

        $account = $this->account->fresh();
        $this->assertFalse($account->setting('portal.enabled'));
        $this->assertTrue($account->setting('portal.other'));
        $this->assertSame(6, $account->setting('reminder_hours'));
        $this->assertNull($rival->fresh()->setting('portal.enabled'));
        $this->assertTrue($this->as($this->account, fn () => AuditLog::query()->where('action', 'portal.settings.updated')->exists()));

        $this->get($this->url('login'))->assertForbidden();

        $this->patch(route('portal-settings.update'), ['enabled' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($this->account->fresh()->setting('portal.enabled'));
        $this->get($this->url('login'))->assertOk();
    }

    public function test_a_workspace_without_a_slug_gets_an_explanation(): void
    {
        $this->account->forceFill(['slug' => null])->save();

        $this->actingAs($this->member())->get(route('portal-settings.index'))->assertOk()->assertSee('No portal link yet');
    }
}
