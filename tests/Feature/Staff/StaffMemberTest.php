<?php

namespace Tests\Feature\Staff;

use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class StaffMemberTest extends TestCase
{
    use CreatesStaff, RefreshDatabase;

    public function test_last_active_owner_cannot_delete_their_own_account(): void
    {
        [$owner, $account] = $this->workspace();
        $other = $this->staff($account, 'owner');
        $other->forceFill(['is_active' => false])->save();

        $this->actingAs($owner)->get(route('profile.edit'))->assertOk()->assertSee('You are the last active owner');
        $this->from(route('profile.edit'))->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasErrorsIn('userDeletion', 'password');
        $this->assertAuthenticatedAs($owner);
        $this->assertNotNull($owner->fresh());

        $other->forceFill(['is_active' => true])->save();
        $this->delete(route('profile.destroy'), ['password' => 'password'])->assertRedirect('/');
        $this->assertNull($owner->fresh());
        $this->assertSame($other->id, (int) $account->fresh()->owner_user_id);
    }

    public function test_staff_phones_accept_every_workspace_country(): void
    {
        $phones = app(\App\Services\Staff\StaffPhone::class);

        foreach (config('workspace.countries') as $code => $country) {
            $this->assertSame('+'.$country['dial'].'701234567', $phones->normalize('0701234567', $code), $code);
        }
    }

    public function test_phone_is_saved_in_e164_and_audited(): void
    {
        [$owner, $account] = $this->workspace();
        $member = $this->staff($account, 'technician');
        $this->actingAs($owner);

        $this->get(route('team.members.show', $member))->assertOk()->assertSee($member->email);

        $this->patch(route('team.members.update', $member), ['phone' => '0700 123 456'])
            ->assertRedirect(route('team.members.show', $member));
        $this->assertSame('+256700123456', $member->fresh()->phone);
        $this->get(route('team.index'))->assertSee('+256700123456');

        $this->patch(route('team.members.update', $member), ['phone' => 'call me'])->assertSessionHasErrors('phone');
        $this->assertSame('+256700123456', $member->fresh()->phone);

        $this->patch(route('team.members.update', $member), ['phone' => ''])->assertSessionHasNoErrors();
        $this->assertNull($member->fresh()->phone);

        $this->tenant($account);
        $this->assertSame(2, AuditLog::query()->where('action', 'staff.phone_changed')->count());
    }

    public function test_deactivating_ends_sessions_and_access(): void
    {
        [$owner, $account] = $this->workspace();
        $member = $this->staff($account, 'support');
        $remember = $member->remember_token;

        config(['session.driver' => 'database']);
        foreach ([$member, $member, $owner] as $user) {
            DB::table('sessions')->insert([
                'id' => Str::random(40), 'user_id' => $user->id, 'payload' => '', 'last_activity' => time(),
            ]);
        }

        $this->tenant($account);
        $token = ApiToken::query()->create([
            'user_id' => $member->id, 'name' => 'Script', 'token_hash' => hash('sha256', 'x'), 'abilities' => [],
        ]);
        app(TenantContext::class)->set(null);

        $this->actingAs($owner)
            ->patch(route('team.members.status', $member), ['is_active' => 0])
            ->assertRedirect(route('team.members.show', $member));

        $member->refresh();
        $this->assertFalse($member->is_active);
        $this->assertNotSame($remember, $member->remember_token);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $member->id)->count());
        $this->assertTrue(DB::table('sessions')->where('user_id', $owner->id)->exists());

        $this->tenant($account);
        $this->assertNotNull($token->fresh()->revoked_at);
        $entry = AuditLog::query()->where('action', 'staff.deactivated')->sole();
        $this->assertSame($owner->id, $entry->user_id);
        $this->assertSame(2, $entry->context['sessions_ended']);

        $this->get(route('team.index'))->assertSee('Inactive');

        $this->patch(route('team.members.status', $member), ['is_active' => 1])->assertRedirect();
        $this->assertTrue($member->fresh()->is_active);
        $this->assertTrue(AuditLog::query()->where('action', 'staff.activated')->exists());
    }

    public function test_a_remaining_session_of_an_inactive_member_is_signed_out(): void
    {
        [, $account] = $this->workspace();
        $member = $this->staff($account, 'admin');

        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($member);

        $member->forceFill(['is_active' => false])->save();
        Auth::forgetGuards();

        $this->get(route('team.index'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNull(session(Auth::guard('web')->getName()));
    }

    public function test_the_last_active_owner_is_kept(): void
    {
        [$owner, $account] = $this->workspace();
        $other = $this->staff($account, 'owner');
        $this->actingAs($owner);

        $this->patch(route('team.members.status', $other), ['is_active' => 0])->assertRedirect();

        $this->get(route('team.members.show', $owner))->assertSee('This account must keep at least one active owner.');
        $this->patch(route('team.members.status', $owner), ['is_active' => 0])->assertStatus(422);
        $this->patch(route('team.update', $owner), ['role' => 'admin'])->assertStatus(422);
        $this->delete(route('team.destroy', $owner))->assertStatus(422);

        $owner->refresh();
        $this->assertTrue($owner->is_active);
        $this->assertSame('owner', $owner->role);

        $this->patch(route('team.update', $other), ['role' => 'viewer'])->assertRedirect();
        $this->assertSame('viewer', $other->fresh()->role);
    }

    public function test_an_owner_who_deactivates_themselves_is_signed_out(): void
    {
        [$owner, $account] = $this->workspace();
        $this->staff($account, 'owner');

        $this->actingAs($owner)
            ->patch(route('team.members.status', $owner), ['is_active' => 0])
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertFalse($owner->fresh()->is_active);
    }

    public function test_password_reset_uses_the_password_broker(): void
    {
        Notification::fake();
        [$owner, $account] = $this->workspace();
        $member = $this->staff($account, 'finance');
        $this->actingAs($owner);

        $this->post(route('team.members.password-reset', $member))
            ->assertRedirect(route('team.members.show', $member))
            ->assertSessionHas('success');

        Notification::assertSentTo($member, ResetPassword::class);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $member->email]);

        $this->post(route('team.members.password-reset', $member))->assertSessionHasErrors('password_reset');

        $this->tenant($account);
        $this->assertSame(1, AuditLog::query()->where('action', 'staff.password_reset_sent')->count());

        $this->patch(route('team.members.status', $member), ['is_active' => 0]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $member->email]);
        $this->post(route('team.members.password-reset', $member))->assertSessionHasErrors('password_reset');
    }

    public function test_staff_actions_need_permission_and_confirmation(): void
    {
        [$owner, $account] = $this->workspace();
        $admin = $this->staff($account, 'admin');
        $member = $this->staff($account, 'viewer');

        foreach ($this->actions($member) as [$method, $url, $data]) {
            $this->actingAs($member)->call($method, $url, $data)->assertForbidden();
            $this->actingAs($owner)->withoutPasswordConfirmation()
                ->call($method, $url, $data)
                ->assertRedirect(route('password.confirm'));
        }

        $this->actingAs($member)->get(route('team.members.show', $member))->assertForbidden();

        foreach ($this->actions($owner) as [$method, $url, $data]) {
            $this->actingAs($admin)->call($method, $url, $data)->assertForbidden();
        }

        $this->assertTrue($member->fresh()->is_active);
        $this->assertNull($member->fresh()->phone);
    }

    public function test_other_accounts_staff_cannot_be_managed(): void
    {
        [$owner] = $this->workspace();
        [, $otherAccount] = $this->workspace('Other');
        $stranger = $this->staff($otherAccount, 'viewer');
        $this->actingAs($owner);

        $this->get(route('team.members.show', $stranger))->assertForbidden();
        foreach ($this->actions($stranger) as [$method, $url, $data]) {
            $this->call($method, $url, $data)->assertForbidden();
        }

        $this->assertTrue($stranger->fresh()->is_active);
        $this->assertNull($stranger->fresh()->phone);
    }

    public function test_role_catalog_highlights_revenue_access(): void
    {
        [$owner] = $this->workspace();

        $this->actingAs($owner)->get(route('team.index'))
            ->assertOk()
            ->assertSee('Revenue figures')
            ->assertSee('Owner, Admin and Finance')
            ->assertSee('View revenue figures');
    }

    private function actions(User $member): array
    {
        return [
            ['PATCH', route('team.members.update', $member), ['phone' => '+256700123456']],
            ['PATCH', route('team.members.status', $member), ['is_active' => 0]],
            ['POST', route('team.members.password-reset', $member), []],
        ];
    }
}
