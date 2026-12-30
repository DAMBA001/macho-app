<?php

namespace Tests\Feature\Radius;

use App\Contracts\AccessAuthorizer;
use App\Data\AccessDecision;
use App\Data\AccessRequest;
use App\Enums\AccessDenialReason;
use App\Enums\PackageStatus;
use App\Enums\PackageType;
use App\Enums\SubscriberStatus;
use App\Models\AccessAttempt;
use App\Models\MikrotikDevice;
use App\Models\NetworkSession;
use App\Models\Subscriber;
use App\Services\Radius\RadiusAccessAuthorizer;
use App\Tenancy\MissingTenantException;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccessAuthorizerTest extends TestCase
{
    use BuildsRadius, RefreshDatabase;

    public function test_the_contract_is_bound(): void
    {
        $this->assertInstanceOf(RadiusAccessAuthorizer::class, app(AccessAuthorizer::class));
    }

    public function test_binding_subscribers_cannot_log_in(): void
    {
        [, $router] = $this->isp(subscriber: ['type' => 'binding']);

        $this->assertSame(AccessDenialReason::BadCredentials, $this->login($router)->reason);
    }

    public function test_an_accepted_login_returns_radius_attributes(): void
    {
        $this->freezeSecond();
        [, $router, $subscriber] = $this->isp(subscriber: ['static_ip' => '10.10.0.50', 'expires_at' => now()->addHour(), 'data_used_bytes' => 1_000]);
        $subscriber->package->update([
            'burst_upload_kbps' => 8000,
            'burst_download_kbps' => 15000,
            'burst_threshold_upload_kbps' => 4000,
            'burst_threshold_download_kbps' => 8000,
            'burst_seconds' => 10,
            'data_cap_bytes' => 5_000_000_000,
            'device_limit' => 2,
        ]);

        $decision = $this->login($router);

        $this->assertTrue($decision->accepted);
        $this->assertTrue($decision->subscriber->is($subscriber));
        $remaining = 5_000_000_000 - 1_000;
        $this->assertSame([
            'Mikrotik-Rate-Limit' => '5000k/10000k 8000k/15000k 4000k/8000k 10/10',
            'Acct-Interim-Interval' => 300,
            'Port-Limit' => 2,
            'Mikrotik-Total-Limit' => $remaining - 4_294_967_296,
            'Mikrotik-Total-Limit-Gigawords' => 1,
            'Framed-IP-Address' => '10.10.0.50',
            'Session-Timeout' => 3600,
        ], $decision->attributes);
        $this->assertSame(0, AccessAttempt::query()->count());
    }

    public function test_optional_attributes_are_left_out_and_grace_extends_the_session(): void
    {
        $this->freezeSecond();
        [, $router, $subscriber] = $this->isp(subscriber: ['expires_at' => null]);

        $this->assertSame([
            'Mikrotik-Rate-Limit' => '5000k/10000k',
            'Acct-Interim-Interval' => 300,
            'Port-Limit' => 1,
        ], $this->login($router)->attributes);

        $subscriber->update(['expires_at' => now()->subMinute(), 'grace_until' => now()->addMinutes(10)]);
        $this->assertSame(600, $this->login($router)->attributes['Session-Timeout']);
    }

    public function test_the_accounting_interval_depends_on_the_package_type(): void
    {
        [$account, $router] = $this->isp();
        $hotspot = Subscriber::factory()->hotspot()->create(['account_id' => $account->id, 'username' => 'bob']);
        $hotspot->package->update(['type' => PackageType::DataBundle, 'data_cap_bytes' => 1000]);

        $attributes = $this->login($router, 'bob', service: 'Login-User')->attributes;

        $this->assertSame(60, $attributes['Acct-Interim-Interval']);
        $this->assertSame(1000, $attributes['Mikrotik-Total-Limit']);
        $this->assertArrayNotHasKey('Mikrotik-Total-Limit-Gigawords', $attributes);
    }

    public function test_archived_and_switched_off_packages_keep_serving_existing_subscribers(): void
    {
        [, $router, $subscriber] = $this->isp();
        $subscriber->package->update(['status' => PackageStatus::Off]);
        $subscriber->package->delete();

        $this->assertTrue($this->login($router)->accepted);
    }

    public function test_refusals_are_stored_with_a_reason_and_without_the_password(): void
    {
        [, $router, $subscriber] = $this->isp();

        $this->assertDenied(AccessDenialReason::UnknownUser, $this->login($router, 'nobody', 'hunter22'));
        $this->assertDenied(AccessDenialReason::BadCredentials, $this->login($router, 'alice', 'hunter22', 'aa-bb-cc-dd-ee-ff'));

        $attempts = AccessAttempt::query()->orderBy('id')->get();
        $this->assertCount(2, $attempts);
        $this->assertNull($attempts[0]->subscriber_id);
        $this->assertSame($subscriber->id, $attempts[1]->subscriber_id);
        $this->assertSame($router->id, $attempts[1]->mikrotik_device_id);
        $this->assertSame('AA:BB:CC:DD:EE:FF', $attempts[1]->mac_address);
        $this->assertFalse($attempts[1]->accepted);
        $this->assertSame(AccessDenialReason::BadCredentials, $attempts[1]->denialReason());
        $this->assertStringNotContainsString('hunter22', json_encode(DB::table('access_attempts')->get()));
    }

    public function test_subscriber_state_and_assignment_are_enforced(): void
    {
        [, $router, $subscriber] = $this->isp();
        $other = $this->router($router->site);
        $package = $subscriber->package;

        $cases = [
            [AccessDenialReason::Paused, ['status' => SubscriberStatus::Paused], ['status' => SubscriberStatus::Active]],
            [AccessDenialReason::Blocked, ['status' => SubscriberStatus::Blocked], ['status' => SubscriberStatus::Active]],
            [AccessDenialReason::Expired, ['expires_at' => now()->subSecond()], ['expires_at' => now()->addDay()]],
            [AccessDenialReason::NoPackage, ['package_id' => null], ['package_id' => $package->id]],
            [AccessDenialReason::WrongRouter, ['mikrotik_device_id' => $other->id], ['mikrotik_device_id' => null]],
            [AccessDenialReason::MacMismatch, ['mac_address' => 'AA:BB:CC:DD:EE:FF'], ['mac_address' => null]],
            [AccessDenialReason::BadCredentials, ['access_password' => null], ['access_password' => 'secret-pass']],
        ];

        foreach ($cases as [$reason, $change, $undo]) {
            $subscriber->update($change);
            $this->assertDenied($reason, $this->login($router));
            $subscriber->update($undo);
        }

        $this->assertDenied(AccessDenialReason::NoPackage, $this->login($router, service: 'Login-User'));

        $package->update(['type' => PackageType::Hotspot]);
        $this->assertDenied(AccessDenialReason::NoPackage, $this->login($router));
        $package->update(['type' => PackageType::Pppoe]);

        $package->routers()->attach($other->id);
        $this->assertDenied(AccessDenialReason::WrongRouter, $this->login($router));
        $package->routers()->attach($router->id);
        $this->assertTrue($this->login($router)->accepted);

        $package->update(['data_cap_bytes' => 100]);
        $subscriber->update(['data_used_bytes' => 100]);
        $this->assertDenied(AccessDenialReason::DataExhausted, $this->login($router));

        $subscriber->delete();
        $this->assertDenied(AccessDenialReason::UnknownUser, $this->login($router));
    }

    public function test_the_device_limit_counts_other_open_sessions(): void
    {
        [, $router, $subscriber] = $this->isp();
        $session = NetworkSession::query()->create([
            'mikrotik_device_id' => $router->id,
            'subscriber_id' => $subscriber->id,
            'session_key' => 'one',
            'acct_session_id' => 'one',
            'username' => 'alice',
            'mac_address' => 'AA:BB:CC:DD:EE:01',
            'started_at' => now(),
            'last_update_at' => now(),
        ]);

        $this->assertDenied(AccessDenialReason::DeviceLimit, $this->login($router, mac: 'AA:BB:CC:DD:EE:02'));
        $this->assertDenied(AccessDenialReason::DeviceLimit, $this->login($router));
        $this->assertTrue($this->login($router, mac: 'AA:BB:CC:DD:EE:01')->accepted);

        $subscriber->package->update(['device_limit' => 2]);
        $this->assertTrue($this->login($router, mac: 'AA:BB:CC:DD:EE:02')->accepted);

        $subscriber->package->update(['device_limit' => 1]);
        $session->update(['stopped_at' => now()]);
        $this->assertTrue($this->login($router)->accepted);
    }

    public function test_logins_stay_inside_the_routers_account(): void
    {
        [$first, $router] = $this->isp('First');
        [, $otherRouter] = $this->isp('Second', ['username' => 'carol', 'access_password' => 'other-pass']);

        $this->assertDenied(AccessDenialReason::UnknownUser, $this->login($otherRouter, 'alice'));

        app(TenantContext::class)->set($first);
        $this->assertDenied(AccessDenialReason::UnknownUser, $this->login($router, 'carol', 'other-pass'));
        $this->assertSame(1, AccessAttempt::query()->count());

        $this->expectException(MissingTenantException::class);
        $this->login($otherRouter, 'carol', 'other-pass');
    }

    public function test_suspended_or_cancelled_workspaces_refuse_radius_logins(): void
    {
        [$account, $router, $subscriber] = $this->isp(subscriber: ['expires_at' => now()->addDay()]);

        $this->assertTrue($this->login($router)->accepted);

        foreach (['suspended', 'cancelled'] as $status) {
            $account->update(['status' => $status]);

            $this->assertDenied(AccessDenialReason::WorkspaceSuspended, $this->login($router));
            $attempt = AccessAttempt::query()->latest('id')->firstOrFail();
            $this->assertSame('workspace_suspended', $attempt->reason);
            $this->assertSame($subscriber->id, $attempt->subscriber_id);
        }

        $account->update(['status' => 'active']);
        $this->assertTrue($this->login($router)->accepted);
    }

    private function login(MikrotikDevice $router, string $username = 'alice', string $password = 'secret-pass', ?string $mac = null, ?string $service = 'Framed-User'): AccessDecision
    {
        return app(AccessAuthorizer::class)->authorize(new AccessRequest($router, $username, $password, $mac, $service));
    }

    private function assertDenied(AccessDenialReason $reason, AccessDecision $decision): void
    {
        $this->assertFalse($decision->accepted);
        $this->assertSame($reason, $decision->reason);
        $this->assertSame([], $decision->attributes);
    }
}
