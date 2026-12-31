<?php

namespace Tests\Feature\Sessions;

use App\Enums\AccessDenialReason;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\MikrotikDevice;
use App\Models\Subscriber;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SessionPagesTest extends TestCase
{
    use BuildsSessions, RefreshDatabase;

    private Account $account;

    private User $owner;

    private MikrotikDevice $router;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = $this->account();
        $this->owner = $this->member($this->account);
        $this->router = $this->router($this->account);
    }

    public function test_lists_online_sessions_and_recent_refusals(): void
    {
        $subscriber = $this->subscriber($this->account, ['name' => 'Grace Nakato', 'username' => 'grace']);
        $this->online($this->router, $subscriber);
        $this->online($this->router, null, ['username' => 'finished-user', 'stopped_at' => now()]);
        $this->refusal($this->router, AccessDenialReason::DeviceLimit->value, ['username' => 'grace', 'subscriber_id' => $subscriber->id]);
        $old = $this->refusal($this->router, AccessDenialReason::Expired->value, ['username' => 'old-refusal']);
        DB::table('access_attempts')->where('id', $old->id)->update(['created_at' => now()->subDays(3)]);
        $this->refusal($this->router, 'expired', ['username' => 'accepted-user', 'accepted' => true]);

        $this->actingAs($this->owner)->get(route('sessions.index'))
            ->assertOk()
            ->assertSee('Grace Nakato')
            ->assertSee('1.5 GB')
            ->assertSee('Device limit reached')
            ->assertSee('Simulated disconnects are on.')
            ->assertDontSee('finished-user')
            ->assertDontSee('old-refusal')
            ->assertDontSee('accepted-user')
            ->assertDontSee('radius-secret-');
    }

    public function test_every_denial_reason_is_readable(): void
    {
        foreach (AccessDenialReason::cases() as $reason) {
            $this->refusal($this->router, $reason->value, ['username' => 'u-'.$reason->value]);
        }

        $response = $this->actingAs($this->owner)->get(route('sessions.index'))->assertOk();

        foreach (['Unknown username', 'Wrong password', 'Service expired', 'Service paused', 'Subscriber blocked',
            'No suitable package', 'Package not available on this router', 'Device limit reached',
            'Data allowance used up', 'Device MAC address does not match', 'Workspace suspended'] as $label) {
            $response->assertSee($label);
        }
    }

    public function test_filters_sessions(): void
    {
        $other = $this->router($this->account, 'Branch Router');
        $pppoe = $this->subscriber($this->account, ['name' => 'Alpha One', 'username' => 'alpha']);
        $hotspot = app(TenantContext::class)->runAs($this->account, fn () => Subscriber::factory()->hotspot()
            ->create(['account_id' => $this->account->id, 'name' => 'Beta Two', 'username' => 'beta']));
        $this->online($this->router, $pppoe, ['framed_ip' => '10.10.0.10']);
        $this->online($other, $hotspot, ['framed_ip' => '10.10.0.20']);
        $this->online($other, null, ['username' => 'gone-user', 'stopped_at' => now()]);

        $this->actingAs($this->owner);

        $this->get(route('sessions.index', ['q' => 'ALPHA']))->assertSee('Alpha One')->assertDontSee('Beta Two');
        $this->get(route('sessions.index', ['q' => '10.10.0.20']))->assertSee('Beta Two')->assertDontSee('Alpha One');
        $this->get(route('sessions.index', ['type' => 'hotspot']))->assertSee('Beta Two')->assertDontSee('Alpha One');
        $this->get(route('sessions.index', ['mikrotik_device_id' => $other->id]))->assertSee('Beta Two')->assertDontSee('Alpha One');
        $this->get(route('sessions.index', ['subscriber_id' => $pppoe->id]))->assertSee('Alpha One')->assertDontSee('Beta Two');
        $this->get(route('sessions.index', ['state' => 'ended']))->assertSee('gone-user')->assertDontSee('Alpha One');
        $this->get(route('sessions.index', ['state' => 'all']))->assertSee('gone-user')->assertSee('Alpha One');
        $this->get(route('sessions.index', ['q' => 'nobody%']))->assertSee('No matching sessions');
    }

    public function test_filters_refusals_by_reason(): void
    {
        $this->refusal($this->router, 'expired', ['username' => 'expired-one']);
        $this->refusal($this->router, 'blocked', ['username' => 'blocked-one']);

        $this->actingAs($this->owner)->get(route('sessions.index', ['reason' => 'blocked']))
            ->assertSee('blocked-one')
            ->assertDontSee('expired-one');
    }

    public function test_empty_state(): void
    {
        $this->actingAs($this->owner)->get(route('sessions.index'))
            ->assertOk()
            ->assertSee('Nobody is online')
            ->assertSee('No refused logins');
    }

    public function test_disconnects_a_session_and_keeps_filters(): void
    {
        $session = $this->online($this->router, $this->subscriber($this->account, ['username' => 'grace']));

        $this->actingAs($this->member($this->account, 'support'))
            ->post(route('sessions.disconnect', $session), ['q' => 'grace'])
            ->assertRedirect(route('sessions.index', ['q' => 'grace']))
            ->assertSessionHas('success');

        $this->assertNotNull($this->reload($session->id)->stopped_at);
        $this->assertSame([$session->id], $this->transport()->sessionIds());

        $this->tenant($this->account);
        $this->assertTrue(AuditLog::query()->where('action', 'session.disconnected')->where('subject_id', $session->id)->exists());
    }

    public function test_reports_a_failed_disconnect(): void
    {
        $session = $this->online($this->router, $this->subscriber($this->account));
        $this->transport()->offline = true;

        $this->actingAs($this->owner)->post(route('sessions.disconnect', $session))
            ->assertRedirect(route('sessions.index'))
            ->assertSessionHas('error');

        $this->assertNull($this->reload($session->id)->stopped_at);
    }

    public function test_permissions(): void
    {
        $session = $this->online($this->router, $this->subscriber($this->account));

        $this->actingAs($this->member($this->account, 'finance'))->get(route('sessions.index'))->assertForbidden();

        $viewer = $this->member($this->account, 'viewer');
        $this->actingAs($viewer)->get(route('sessions.index'))
            ->assertOk()
            ->assertDontSee(route('sessions.disconnect', $session), false);
        $this->actingAs($viewer)->post(route('sessions.disconnect', $session))->assertForbidden();

        $this->assertNull($this->reload($session->id)->stopped_at);
    }

    public function test_other_accounts_are_hidden(): void
    {
        $rival = $this->account('Rival');
        $router = $this->router($rival, 'Rival Router');
        $subscriber = $this->subscriber($rival, ['name' => 'Rival Customer']);
        $session = $this->online($router, $subscriber);
        $this->refusal($router, 'expired', ['username' => 'rival-refusal']);

        $this->actingAs($this->owner)->get(route('sessions.index'))
            ->assertOk()
            ->assertDontSee('Rival Customer')
            ->assertDontSee('Rival Router')
            ->assertDontSee('rival-refusal');

        $this->post(route('sessions.disconnect', $session->id))->assertNotFound();
        $this->get(route('sessions.index', ['mikrotik_device_id' => $router->id]))->assertSessionHasErrors('mikrotik_device_id');
        $this->get(route('sessions.index', ['subscriber_id' => $subscriber->id]))->assertSessionHasErrors('subscriber_id');

        $this->assertNull($this->reload($session->id)->stopped_at);
        $this->assertSame([], $this->transport()->requests);
    }
}
