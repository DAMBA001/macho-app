<?php

namespace Tests\Feature\Portal;

use App\Contracts\SubscriberService;
use App\Enums\AuditSource;
use App\Enums\SubscriberStatus;
use App\Enums\SubscriberType;
use App\Models\AuditLog;
use App\Models\Subscriber;
use App\Models\Subscription;
use App\Services\Portal\PortalAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class PortalAuthTest extends TestCase
{
    use BuildsPortal, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    public function test_subscribers_sign_in_with_their_pppoe_credentials(): void
    {
        $this->get($this->url())->assertRedirect($this->url('login'));
        $this->get($this->url('login'))->assertOk()->assertSee('Acme');

        $before = session()->getId();
        $this->signIn();

        $this->assertNotSame($before, session()->getId());
        $this->assertSame($this->subscriber->id, session(PortalAuth::SESSION_KEY)['subscriber_id']);
        $this->assertStringNotContainsString('secret-pass', json_encode(session(PortalAuth::SESSION_KEY)));
        $this->assertFalse(Auth::guard('web')->check());

        $this->get($this->url())->assertOk()->assertSee('Alice Nakato')->assertDontSee('secret-pass');
        $this->get($this->url('login'))->assertRedirect($this->url());

        $log = $this->as($this->account, fn () => AuditLog::query()->where('action', 'portal.login')->sole());
        $this->assertSame(AuditSource::Portal, $log->source);
        $this->assertNull($log->user_id);

        $this->post($this->url('logout'))->assertRedirect($this->url('login'));
        $this->assertNull(session(PortalAuth::SESSION_KEY));
        $this->get($this->url())->assertRedirect($this->url('login'));
    }

    public function test_every_refusal_gives_the_same_error(): void
    {
        $hotspot = $this->as($this->account, fn () => Subscriber::factory()->hotspot()->create(['username' => 'hot']));
        $blocked = $this->customer(null, ['username' => 'blocked', 'status' => SubscriberStatus::Blocked]);
        $deleted = $this->customer(null, ['username' => 'gone']);
        $this->as($this->account, fn () => $deleted->delete());
        $rival = $this->workspace('Rival');
        $this->customer($rival, ['username' => 'foreign']);

        $attempts = [
            ['username' => 'alice', 'password' => 'wrong'],
            ['username' => 'nobody', 'password' => 'secret-pass'],
            ['username' => $hotspot->username, 'password' => 'secret-pass'],
            ['username' => $blocked->username, 'password' => 'secret-pass'],
            ['username' => 'gone', 'password' => 'secret-pass'],
            ['username' => 'foreign', 'password' => 'secret-pass'],
            ['username' => ['alice'], 'password' => 'secret-pass'],
            ['username' => "ali\0ce", 'password' => 'secret-pass'],
            ['username' => 'alice', 'password' => ''],
        ];

        foreach ($attempts as $attempt) {
            $this->post($this->url('login.store'), $attempt)
                ->assertRedirect($this->url('login'))
                ->assertSessionHasErrors(['login' => 'The username or password is incorrect.']);
            $this->assertNull(session(PortalAuth::SESSION_KEY));
            $this->assertNull(session()->getOldInput('password'));
        }
    }

    public function test_sign_in_is_rate_limited_per_username_and_per_ip(): void
    {
        config(['portal.limits.login.per_identifier' => 2, 'portal.limits.login.per_ip' => 4]);

        $this->post($this->url('login.store'), ['username' => 'alice', 'password' => 'x'])->assertRedirect();
        $this->post($this->url('login.store'), ['username' => 'ALICE', 'password' => 'x'])->assertRedirect();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
            ->post($this->url('login.store'), ['username' => 'alice', 'password' => 'secret-pass'])
            ->assertStatus(429)->assertSee('Too many attempts');

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->post($this->url('login.store'), ['username' => 'b1', 'password' => 'x'])->assertRedirect();
        $this->post($this->url('login.store'), ['username' => 'b2', 'password' => 'x'])->assertRedirect();
        $this->post($this->url('login.store'), ['username' => 'b3', 'password' => 'x'])->assertStatus(429);
    }

    public function test_the_session_ends_when_the_subscriber_is_blocked_deleted_or_gets_a_new_password(): void
    {
        $service = app(SubscriberService::class);

        $this->signIn();
        $this->as($this->account, fn () => $service->update($this->subscriber, ['access_password' => 'another-pass']));
        $this->get($this->url())->assertRedirect($this->url('login'));
        $this->assertNull(session(PortalAuth::SESSION_KEY));

        $this->signIn();
        $this->as($this->account, fn () => $service->block($this->subscriber, 'Abuse'));
        $this->get($this->url())->assertRedirect($this->url('login'));
        $this->as($this->account, fn () => $service->unblock($this->subscriber));
        $this->get($this->url())->assertRedirect($this->url('login'));

        $this->signIn();
        $this->as($this->account, fn () => $service->delete($this->subscriber));
        $this->get($this->url())->assertRedirect($this->url('login'));
    }

    public function test_the_session_expires_and_ends_when_the_type_changes(): void
    {
        $this->signIn();
        $this->travel(481)->minutes();
        $this->get($this->url())->assertRedirect($this->url('login'));

        $this->signIn();
        $this->as($this->account, fn () => $this->subscriber->forceFill(['type' => SubscriberType::Hotspot])->save());
        $this->get($this->url())->assertRedirect($this->url('login'));
    }

    public function test_a_session_does_not_carry_over_to_another_workspace(): void
    {
        $rival = $this->workspace('Rival');
        $this->customer($rival, ['username' => 'alice', 'access_password' => 'rival-pass', 'name' => 'Rival Alice']);

        $this->signIn();
        $this->get($this->url('home', [], $rival))->assertRedirect($this->url('login', [], $rival));
        $this->get($this->url())->assertOk()->assertDontSee('Rival Alice');
    }

    public function test_staff_and_portal_sign_ins_are_separate(): void
    {
        $owner = $this->member();
        $this->actingAs($owner);
        $this->get($this->url())->assertRedirect($this->url('login'));

        $this->signIn();
        $this->post($this->url('logout'));
        $this->assertAuthenticatedAs($owner);

        $this->newBrowser();
        $this->signIn();
        $this->get(route('portal-settings.index'))->assertRedirect(route('login'));
    }

    public function test_unavailable_portals_are_refused(): void
    {
        $this->get('/portal/missing-workspace')->assertNotFound();

        $this->signIn();
        $this->account->forceFill(['settings' => ['portal' => ['enabled' => false]]])->save();
        $this->get($this->url())->assertForbidden()->assertSee('Portal unavailable');
        $this->post($this->url('login.store'), ['username' => 'alice', 'password' => 'secret-pass'])->assertForbidden();

        $this->account->forceFill(['settings' => []])->save();
        $this->as($this->account, fn () => Subscription::query()->where('account_id', $this->account->id)->update(['status' => 'cancelled']));
        $this->get($this->url())->assertForbidden()->assertSee('Portal unavailable');
    }

    public function test_portal_pages_are_branded_and_escape_terms(): void
    {
        $this->account->forceFill(['brand_name' => 'Sky Net', 'brand_color' => '#123456', 'terms' => '<script>alert(1)</script>'])->save();

        $response = $this->get($this->url('login'))->assertOk()
            ->assertSee('Sky Net')
            ->assertSee('--brand: #123456', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);

        $this->assertStringContainsString("default-src 'none'", (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->get($this->url('logo'))->assertNotFound();
    }
}
