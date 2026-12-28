<?php

namespace Tests\Feature\Foundation;

use App\Enums\Permission;
use App\Enums\Role;
use App\Services\RolePermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RolePermissionTest extends TestCase
{
    use CreatesMonitoringAccount, RefreshDatabase;

    public function test_monitoring_access_follows_the_permission_catalog(): void
    {
        [, $account] = $this->monitoringAccount();
        $service = app(RolePermissionService::class);

        foreach (Role::cases() as $role) {
            $user = $this->member($account, $role->value);

            $this->assertSame($role->allows(Permission::StaffManage), $service->canManageTeam($user));
            $this->assertSame($role->allows(Permission::PlatformBillingManage), $service->canManageBilling($user));
            $this->assertSame($role->allows(Permission::RoutersManage), $service->canManageOperationalData($user));
            $this->assertSame($role->allows(Permission::RoutersOperate), $service->canRunOperationalActions($user));
            $this->assertSame($role->allows(Permission::RoutersView), $service->canReadOperationalData($user));
        }
    }

    public function test_unknown_roles_and_inactive_users_get_nothing(): void
    {
        [$owner, $account] = $this->monitoringAccount();
        $unknown = $this->member($account, 'mystery');
        $inactive = $this->member($account, 'admin');
        $inactive->forceFill(['is_active' => false])->save();

        foreach ([$unknown, $inactive] as $user) {
            $this->actingAs($user)->get(route('dashboard'))->assertForbidden();
            $this->actingAs($user)->get(route('sites.index'))->assertForbidden();
            $this->actingAs($user)->get(route('team.index'))->assertForbidden();
        }

        $this->assertTrue(app(RolePermissionService::class)->canChangeTeamMember($owner, $unknown));
    }

    public function test_roles_without_router_access_cannot_open_monitoring(): void
    {
        [, $account, $site] = $this->monitoringAccount();

        foreach ([Role::Finance, Role::Sales] as $role) {
            $this->actingAs($this->member($account, $role->value));

            $this->get(route('dashboard'))
                ->assertOk()
                ->assertSee('Network monitoring is not part of your role')
                ->assertDontSee($site->name)
                ->assertDontSee(route('sites.index'));
            $this->get(route('sites.index'))->assertForbidden();
            $this->get(route('reports.index'))->assertForbidden();
            $this->get(route('notification-settings.index'))->assertForbidden();
            $this->get(route('profile.edit'))->assertOk();
        }

        $this->actingAs($this->member($account, Role::Support->value))
            ->get(route('sites.show', $site))
            ->assertOk();
    }

    public function test_limited_roles_still_need_verification_and_a_subscription(): void
    {
        [, $account] = $this->monitoringAccount();
        $user = $this->member($account, Role::Finance->value);

        $user->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('verification.notice'));

        $user->forceFill(['email_verified_at' => now()])->save();
        $account->update(['status' => 'suspended']);
        $this->actingAs($user->fresh())->get(route('dashboard'))->assertForbidden()->assertSee('Subscription required');
    }

    public function test_team_screen_offers_every_built_in_role(): void
    {
        [$owner, $account] = $this->monitoringAccount();
        $this->actingAs($owner);

        $page = $this->get(route('team.index'))->assertOk()->assertSee('Role permissions');

        foreach (Role::cases() as $role) {
            $page->assertSee('value="'.$role->value.'"', false);

            $this->post(route('team.store'), [
                'name' => $role->name,
                'email' => $role->value.'@example.com',
                'role' => $role->value,
                'password' => 'temporary-password',
            ])->assertSessionHasNoErrors();

            $this->assertDatabaseHas('users', ['account_id' => $account->id, 'email' => $role->value.'@example.com', 'role' => $role->value]);
        }

        $this->post(route('team.store'), [
            'name' => 'Nobody', 'email' => 'nobody@example.com', 'role' => 'mystery', 'password' => 'temporary-password',
        ])->assertSessionHasErrors('role');
    }

    public function test_admins_cannot_grant_the_owner_role(): void
    {
        [, $account] = $this->monitoringAccount();
        $admin = $this->member($account, 'admin');
        $member = $this->member($account, 'viewer');
        $this->actingAs($admin);

        $this->get(route('team.index'))->assertOk()->assertDontSee('value="owner"', false);
        $this->patch(route('team.update', $member), ['role' => 'owner'])->assertForbidden();
        $this->patch(route('team.update', $member), ['role' => 'finance'])->assertRedirect();
        $this->assertSame('finance', $member->fresh()->role);
    }
}
