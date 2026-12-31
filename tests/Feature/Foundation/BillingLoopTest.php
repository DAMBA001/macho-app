<?php

namespace Tests\Feature\Foundation;

use App\Enums\DurationUnit;
use App\Enums\MessageStatus;
use App\Enums\PaymentStatus;
use App\Models\AccessAttempt;
use App\Models\Account;
use App\Models\Integration;
use App\Models\LedgerEntry;
use App\Models\Message;
use App\Models\NetworkSession;
use App\Models\Package;
use App\Models\ServiceExtension;
use App\Models\Site;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Payments\Gateways\SimulatorGateway;
use App\Services\Sessions\DisconnectTransport;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Radius\BuildsRadius;
use Tests\TestCase;

class BillingLoopTest extends TestCase
{
    use BuildsRadius, RefreshDatabase;

    private const SECRET = 'bridge-secret-for-tests-0123456789abcdef';

    private string $ip;

    public function test_a_payment_gives_access_once_and_expiry_cuts_it_off(): void
    {
        config(['radius.bridge.secret' => self::SECRET, 'payments.simulator.auto_settle' => false]);
        $this->travelTo(now()->startOfMinute());

        $account = Account::query()->create(['company_name' => 'Loop ISP', 'status' => 'trial']);
        $owner = User::factory()->create(['account_id' => $account->id, 'role' => 'owner']);
        $tenant = app(TenantContext::class);
        $tenant->set($account);
        $site = Site::query()->create(['account_id' => $account->id, 'name' => 'Main', 'status' => 'active']);
        $router = $this->router($site);
        $this->ip = $this->tunnelIp($router);
        $package = Package::factory()->create(['duration_value' => 1, 'duration_unit' => DurationUnit::Day]);
        $tenant->set(null);

        $this->actingAs($owner)->post(route('subscribers.store'), [
            'type' => 'pppoe',
            'name' => 'Alice',
            'username' => 'alice',
            'access_password' => 'secret-pass',
            'phone' => '+256700123456',
            'package_id' => $package->id,
            'mikrotik_device_id' => $router->id,
        ])->assertSessionHasNoErrors();
        $subscriber = Subscriber::query()->sole();

        $this->radius('authorize', $this->login())->assertUnauthorized();

        $this->actingAs($owner)->post(route('payments.store'), [
            'method' => 'mobile_money',
            'purpose' => 'renewal',
            'subscriber_id' => $subscriber->id,
            'amount' => '50000',
            'payer_phone' => '+256700123456',
            'renews_service' => 1,
        ])->assertSessionHasNoErrors();
        $payment = $subscriber->payments()->sole();
        $this->assertSame(PaymentStatus::Pending, $payment->status);

        $integration = Integration::query()->where('provider', SimulatorGateway::PROVIDER)->where('kind', 'payment')->sole();
        $callback = app(SimulatorGateway::class)->callbackFor($integration, $payment);
        $header = (string) config('payments.simulator.signature_header');

        foreach ([1, 2] as $attempt) {
            $this->asGuest();
            $this->call('POST', $callback->getPathInfo(), [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_'.strtoupper(str_replace('-', '_', $header)) => $callback->header($header),
            ], $callback->getContent())->assertSuccessful();
        }

        $tenant->runAs($account, function () use ($subscriber, $payment) {
            $this->assertSame(PaymentStatus::Confirmed, $payment->fresh()->status);
            $this->assertSame(1, LedgerEntry::query()->count());
            $this->assertSame(1, ServiceExtension::query()->count());
            $this->assertTrue($subscriber->fresh()->expires_at->equalTo(now()->addDay()));
            $this->assertSame(MessageStatus::Delivered, Message::query()->where('event', 'payment_received')->sole()->status);
        });

        $this->radius('authorize', $this->login())->assertOk()
            ->assertJsonPath('reply:Mikrotik-Rate-Limit.value.0', '5000k/10000k');
        $this->radius('accounting', $this->accounting('Start'))->assertNoContent();

        $this->actingAs($owner)->get(route('sessions.index', ['subscriber_id' => $subscriber->id]))->assertOk()->assertSee('alice');
        $this->get(route('subscribers.show', $subscriber))->assertOk()
            ->assertSee(route('payments.index', ['subscriber_id' => $subscriber->id]))
            ->assertSee(route('sessions.index', ['subscriber_id' => $subscriber->id]))
            ->assertSee(route('messages.index', ['subscriber_id' => $subscriber->id]));

        $this->travel(1)->days();
        $this->travel(1)->minutes();
        $this->asGuest();
        $expiry = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'sessions:expire-subscribers');
        $expiry->run($this->app);
        $expiry->run($this->app);

        $session = $tenant->runAs($account, fn () => NetworkSession::query()->sole());
        $this->assertNotNull($session->stopped_at);
        $this->assertSame([$session->id], app(DisconnectTransport::class)->sessionIds());

        $this->radius('accounting', $this->accounting('Stop', ['Acct-Input-Octets' => 400, 'Acct-Output-Octets' => 600, 'Acct-Terminate-Cause' => 'Admin-Reset']))->assertNoContent();
        $this->radius('accounting', $this->accounting('Interim-Update', ['Acct-Input-Octets' => 400, 'Acct-Output-Octets' => 600]))->assertNoContent();
        $this->radius('authorize', $this->login())->assertUnauthorized();

        $tenant->runAs($account, function () use ($subscriber, $session) {
            $closed = $session->fresh();
            $this->assertNotNull($closed->stopped_at);
            $this->assertSame(NetworkSession::DISCONNECTED, $closed->terminate_cause);
            $this->assertSame(1000, $subscriber->fresh()->data_used_bytes);
            $this->assertSame('expired', AccessAttempt::query()->latest('id')->first()->reason);
            $this->assertSame(1, Message::query()->where('event', 'expired')->count());
        });

        config(['payments.simulator.auto_settle' => true]);
        $this->actingAs($owner)->post(route('payments.store'), [
            'method' => 'mobile_money',
            'purpose' => 'renewal',
            'subscriber_id' => $subscriber->id,
            'amount' => '50000',
            'payer_phone' => '+256700123456',
            'renews_service' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertSame(0, $subscriber->fresh()->data_used_bytes);
        $this->radius('authorize', $this->login())->assertOk();

        $this->radius('accounting', $this->accounting('Start', ['Acct-Session-Id' => '81a00002', 'Acct-Unique-Session-Id' => 'loop-2']))->assertNoContent();
        $renewal = $tenant->runAs($account, fn () => $subscriber->payments()->latest('id')->first());
        $this->actingAs($owner)->post(route('payments.reverse', $renewal), ['reason' => 'Mistake'])->assertSessionHas('success');

        $this->assertSame(2, count(app(DisconnectTransport::class)->sessionIds()));
        $this->assertSame(0, $tenant->runAs($account, fn () => NetworkSession::query()->online()->count()));
        $this->radius('authorize', $this->login())->assertUnauthorized();
    }

    private function asGuest(): void
    {
        Auth::forgetGuards();
        $this->flushSession();
        $this->flushHeaders();
        app(TenantContext::class)->set(null);
    }

    private function radius(string $endpoint, array $attributes): TestResponse
    {
        $this->asGuest();
        $response = $this->withToken(self::SECRET)->postJson("/api/radius/{$endpoint}?tunnel_ip={$this->ip}", $attributes);
        $this->flushHeaders();

        return $response;
    }

    private function login(): array
    {
        return ['User-Name' => 'alice', 'User-Password' => 'secret-pass', 'Service-Type' => 'Framed-User'];
    }

    private function accounting(string $status, array $extra = []): array
    {
        return $extra + [
            'Acct-Status-Type' => $status,
            'User-Name' => 'alice',
            'Acct-Session-Id' => '81a00001',
            'Acct-Unique-Session-Id' => 'loop-1',
            'Framed-IP-Address' => '10.10.0.5',
            'Service-Type' => 'Framed-User',
        ];
    }
}
