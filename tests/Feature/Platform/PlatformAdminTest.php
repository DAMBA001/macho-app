<?php

namespace Tests\Feature\Platform;

use App\Enums\AuditSource;
use App\Models\AuditLog;
use App\Models\MikrotikDevice;
use App\Models\Site;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Platform\WorkspaceSuspension;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Workspace\CreatesWorkspace;
use Tests\TestCase;

class PlatformAdminTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_only_active_platform_admins_reach_the_console(): void
    {
        $this->get('/platform')->assertRedirect(route('login'));

        $account = $this->workspace();
        $other = $this->workspace('Other ISP');
        $owner = $this->staff($account);
        $inactive = $this->admin();
        $inactive->forceFill(['is_active' => false])->save();
        $admin = $this->admin();

        $this->actingAs($owner)->get(route('platform.index'))->assertNotFound();
        $this->get(route('platform.workspaces.suspend.confirm', $other->id))->assertNotFound();
        $this->post(route('platform.workspaces.suspend', $other->id), ['reason' => 'Nope'])->assertNotFound();
        $this->get(route('platform.workspaces.restore.confirm', $other->id))->assertNotFound();
        $this->post(route('platform.workspaces.restore', $other->id), ['reason' => 'Nope'])->assertNotFound();
        $this->withoutPasswordConfirmation()->post(route('platform.workspaces.suspend', $other->id), ['reason' => 'Nope'])->assertNotFound();
        $this->get(route('dashboard'))->assertOk()->assertDontSee(route('platform.index'), false);

        $this->actingAs($inactive)->get(route('platform.index'))->assertNotFound();

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertSee(route('platform.index'), false);
        $this->assertSame('trial', $other->fresh()->status);
    }

    public function test_console_works_without_an_active_workspace_subscription(): void
    {
        $admin = $this->admin();
        $admin->account->update(['status' => 'cancelled']);

        $this->actingAs($admin->fresh())->get(route('platform.index'))->assertOk();

        $rootless = User::factory()->create();
        $rootless->forceFill(['is_platform_admin' => true])->save();
        $this->actingAs($rootless)->get(route('platform.index'))->assertOk();
    }

    public function test_list_shows_workspace_details_and_counts(): void
    {
        $admin = $this->admin();
        $isp = $this->workspace('Kampala Fibre', ['slug' => 'kampala-fibre', 'status' => 'active']);
        $owner = $this->staff($isp);
        $isp->update(['owner_user_id' => $owner->id]);

        app(TenantContext::class)->runAs($isp, function () use ($isp) {
            Subscriber::factory()->count(3)->create(['account_id' => $isp->id]);
            Subscriber::factory()->create(['account_id' => $isp->id])->delete();

            $site = Site::query()->create(['account_id' => $isp->id, 'name' => 'Main', 'status' => 'active']);
            foreach (['Edge', 'Core'] as $name) {
                MikrotikDevice::query()->create([
                    'account_id' => $isp->id, 'site_id' => $site->id, 'name' => $name, 'host' => '192.168.88.1',
                    'ssh_port' => 22, 'username' => 'admin', 'connection_type' => 'ssh', 'status' => 'online',
                ]);
            }
        });

        $response = $this->actingAs($admin)->get(route('platform.index'))
            ->assertOk()
            ->assertSee('Kampala Fibre')
            ->assertSee('kampala-fibre')
            ->assertSee($owner->email)
            ->assertSee('Test Plan');

        $summaries = $response->viewData('summaries');
        $this->assertSame(['owner_email' => $owner->email, 'plan' => 'Test Plan', 'subscribers' => 3, 'routers' => 2], $summaries[$isp->id]);
        $this->assertSame(0, $summaries[$admin->account_id]['subscribers']);
        $this->assertSame($admin->email, $summaries[$admin->account_id]['owner_email']);
        $this->assertFalse(app(TenantContext::class)->isBypassed());
    }

    public function test_list_can_be_searched_and_is_paginated(): void
    {
        $admin = $this->admin();
        $this->workspace('Northern Link', ['slug' => 'gulu-net']);
        $this->workspace('Southern Waves', ['slug' => 'masaka']);

        $this->actingAs($admin)->get(route('platform.index', ['q' => 'northern']))
            ->assertOk()->assertSee('Northern Link')->assertDontSee('Southern Waves');
        $this->get(route('platform.index', ['q' => 'MASAKA']))
            ->assertOk()->assertSee('Southern Waves')->assertDontSee('Northern Link');
        $this->get(route('platform.index', ['q' => '%']))
            ->assertOk()->assertSee('No matching workspaces');
        $this->get(route('platform.index').'?q[]=x')->assertOk()->assertSee('Northern Link');

        config(['platform.per_page' => 2]);
        $first = $this->get(route('platform.index'))->assertOk()->viewData('workspaces');
        $this->assertSame(3, $first->total());
        $this->assertCount(2, $first->items());
        $this->assertCount(1, $this->get(route('platform.index', ['page' => 2]))->assertOk()->viewData('workspaces')->items());

        $search = $this->get(route('platform.index', ['q' => 'n']))->assertOk()->viewData('workspaces');
        $this->assertStringContainsString('q=n', $search->url(2));
    }

    public function test_suspending_locks_staff_out_and_restoring_brings_access_back(): void
    {
        $admin = $this->admin();
        $isp = $this->workspace('Jinja Wireless', ['status' => 'active']);
        $owner = $this->staff($isp);

        $this->actingAs($owner)->get(route('subscribers.index'))->assertOk();

        $this->actingAs($admin)->get(route('platform.workspaces.suspend.confirm', $isp->id))
            ->assertOk()->assertSee('Suspend Jinja Wireless');
        $this->post(route('platform.workspaces.suspend', $isp->id), ['reason' => 'Unpaid platform invoice'])
            ->assertRedirect(route('platform.index'));
        $this->assertSame('suspended', $isp->fresh()->status);

        $this->get(route('platform.index'))->assertSee('Test Plan')->assertSee('Restore');

        $this->actingAs($owner->fresh())->get(route('subscribers.index'))->assertForbidden()->assertSee('This account is suspended');
        $this->get(route('dashboard'))->assertForbidden();

        $this->actingAs($admin)->get(route('platform.workspaces.restore.confirm', $isp->id))
            ->assertOk()->assertSee('Unpaid platform invoice')->assertSee('previous status: active');
        $this->post(route('platform.workspaces.restore', $isp->id), ['reason' => 'Invoice settled'])
            ->assertRedirect(route('platform.index'));
        $this->assertSame('active', $isp->fresh()->status);

        $this->actingAs($owner->fresh())->get(route('subscribers.index'))->assertOk();
        $this->get(route('dashboard'))->assertOk();
        $this->get(route('audit.index'))->assertOk()->assertSee('Workspace suspended')->assertSee('Workspace restored');

        $entries = app(TenantContext::class)->runAs($isp, fn () => AuditLog::query()->orderBy('id')->get());
        $this->assertSame([WorkspaceSuspension::SUSPENDED_ACTION, WorkspaceSuspension::RESTORED_ACTION], $entries->pluck('action')->all());

        [$suspended, $restored] = $entries->all();
        $this->assertSame(['status' => 'active'], $suspended->old_values);
        $this->assertSame(['status' => 'suspended'], $suspended->new_values);
        $this->assertSame('active', $suspended->context['previous_status']);
        $this->assertSame('Unpaid platform invoice', $suspended->context['reason']);
        $this->assertSame($admin->id, (int) $suspended->user_id);
        $this->assertSame(AuditSource::System, $suspended->source);
        $this->assertSame(['status' => 'active'], $restored->new_values);
        $this->assertSame('active', $restored->context['previous_status']);
        $this->assertSame('Invoice settled', $restored->context['reason']);

        $this->get(route('audit.show', $suspended->id))->assertOk()->assertSee('Unpaid platform invoice');

        $this->assertSame(0, app(TenantContext::class)->runAs($admin->account_id, fn () => AuditLog::query()->count()));
    }

    public function test_restore_uses_the_latest_suspension(): void
    {
        $admin = $this->admin();
        $isp = $this->workspace('Mbale Net');
        $legacy = $this->workspace('Legacy Net', ['status' => 'suspended']);

        $this->actingAs($admin)->post(route('platform.workspaces.suspend', $isp->id), ['reason' => 'First']);
        $this->post(route('platform.workspaces.restore', $isp->id), ['reason' => 'Back']);
        $this->assertSame('trial', $isp->fresh()->status);

        $isp->fresh()->update(['status' => 'active']);
        $this->post(route('platform.workspaces.suspend', $isp->id), ['reason' => 'Second']);
        $this->post(route('platform.workspaces.restore', $isp->id), ['reason' => 'Back again']);
        $this->assertSame('active', $isp->fresh()->status);

        $this->post(route('platform.workspaces.restore', $legacy->id), ['reason' => 'Reviewed'])->assertRedirect(route('platform.index'));
        $this->assertSame(config('platform.fallback_restore_status'), $legacy->fresh()->status);
    }

    public function test_status_changes_require_reconfirmation_and_a_reason(): void
    {
        foreach (['suspend.confirm', 'suspend', 'restore.confirm', 'restore'] as $name) {
            $this->assertContains('reconfirm', Route::getRoutes()->getByName('platform.workspaces.'.$name)->gatherMiddleware());
        }

        $admin = $this->admin();
        $isp = $this->workspace('Lira Net');

        $this->actingAs($admin)->withoutPasswordConfirmation()
            ->post(route('platform.workspaces.suspend', $isp->id), ['reason' => 'Test'])
            ->assertRedirect(route('password.confirm'));
        $this->get(route('platform.workspaces.suspend.confirm', $isp->id))->assertRedirect(route('password.confirm'));

        $this->actingAs($admin)->post(route('platform.workspaces.suspend', $isp->id), ['reason' => '   '])
            ->assertSessionHasErrors('reason');
        $this->post(route('platform.workspaces.suspend', $isp->id), ['reason' => str_repeat('a', 501)])
            ->assertSessionHasErrors('reason');
        $this->assertSame('trial', $isp->fresh()->status);

        $this->post(route('platform.workspaces.suspend', $isp->id), ['reason' => 'Test']);
        $this->post(route('platform.workspaces.suspend', $isp->id), ['reason' => 'Again'])->assertSessionHasErrors('workspace');
        $this->post(route('platform.workspaces.restore', $isp->id))->assertSessionHasErrors('reason');
        $this->withoutPasswordConfirmation()->post(route('platform.workspaces.restore', $isp->id), ['reason' => 'Back'])
            ->assertRedirect(route('password.confirm'));
        $this->assertSame('suspended', $isp->fresh()->status);

        $this->actingAs($admin)->post(route('platform.workspaces.restore', $isp->id), ['reason' => 'Back']);
        $this->post(route('platform.workspaces.restore', $isp->id), ['reason' => 'Back'])->assertSessionHasErrors('workspace');
        $this->get(route('platform.workspaces.suspend.confirm', 999999))->assertNotFound();
    }

    public function test_admins_cannot_suspend_their_own_workspace(): void
    {
        $admin = $this->admin();
        $own = $admin->account;
        $owned = $this->workspace('Owned Elsewhere', ['owner_user_id' => $admin->id]);

        $this->actingAs($admin)->get(route('platform.index'))
            ->assertSee('Your workspace')
            ->assertDontSee(route('platform.workspaces.suspend.confirm', $own->id), false);
        $this->get(route('platform.workspaces.suspend.confirm', $own->id))->assertRedirect(route('platform.index'));
        $this->post(route('platform.workspaces.suspend', $own->id), ['reason' => 'Oops'])->assertSessionHasErrors('workspace');

        $this->post(route('platform.workspaces.suspend', $owned->id), ['reason' => 'Oops'])->assertSessionHasErrors('workspace');

        $this->assertSame('trial', $own->fresh()->status);
        $this->assertSame('trial', $owned->fresh()->status);
    }

    public function test_commands_grant_and_revoke_platform_admin_access(): void
    {
        $user = $this->staff($this->workspace());
        $user->fill(['is_platform_admin' => true]);
        $this->assertFalse((bool) $user->is_platform_admin);

        $this->artisan('platform:grant-admin', ['email' => strtoupper($user->email)])->assertSuccessful();
        $this->assertTrue($user->fresh()->is_platform_admin);
        $this->actingAs($user->fresh())->get(route('platform.index'))->assertOk();

        $this->artisan('platform:grant-admin', ['email' => $user->email])->assertSuccessful();
        $this->artisan('platform:revoke-admin', ['email' => $user->email])->assertSuccessful();
        $this->assertFalse($user->fresh()->is_platform_admin);
        $this->actingAs($user->fresh())->get(route('platform.index'))->assertNotFound();

        $this->artisan('platform:grant-admin', ['email' => 'missing@example.com'])->assertFailed();
        $this->artisan('platform:revoke-admin', ['email' => 'missing@example.com'])->assertFailed();

        $user->forceFill(['is_active' => false])->save();
        $this->artisan('platform:grant-admin', ['email' => $user->email])->assertFailed();
        $this->assertFalse($user->fresh()->is_platform_admin);
    }

    private function admin(): User
    {
        $user = $this->staff($this->workspace('Platform HQ'));
        $user->forceFill(['is_platform_admin' => true])->save();

        return $user;
    }
}
