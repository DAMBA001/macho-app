<?php

namespace Tests\Feature\Radius;

use App\Contracts\SessionAccounting;
use App\Contracts\SessionController;
use App\Data\AccountingUpdate;
use App\Jobs\Radius\CloseStaleSessions;
use App\Models\AuditLog;
use App\Models\MikrotikDevice;
use App\Models\NetworkSession;
use App\Models\Subscriber;
use App\Services\Radius\RadiusSessionAccounting;
use App\Tenancy\MissingTenantException;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class SessionAccountingTest extends TestCase
{
    use BuildsRadius, RefreshDatabase;

    public function test_records_are_applied_once_and_only_new_bytes_are_added(): void
    {
        $this->freezeSecond();
        [, $router, $subscriber] = $this->isp();
        $start = CarbonImmutable::now();

        $this->assertInstanceOf(RadiusSessionAccounting::class, app(SessionAccounting::class));

        $this->record($router, 'Start', $start);
        $this->record($router, 'Start', $start);
        $this->record($router, 'Interim-Update', $start->addMinutes(5), 100, 900);
        $this->record($router, 'Interim-Update', $start->addMinutes(5), 100, 900);
        $this->record($router, 'Interim-Update', $start->addMinutes(2), 50, 400);

        $session = NetworkSession::query()->sole();
        $this->assertTrue($session->isOnline());
        $this->assertSame($subscriber->id, $session->subscriber_id);
        $this->assertSame('pppoe', $session->service_type);
        $this->assertSame(1000, $session->totalBytes());
        $this->assertTrue($session->last_update_at->equalTo($start->addMinutes(5)));
        $this->assertSame(1000, $subscriber->fresh()->data_used_bytes);

        $this->record($router, 'Stop', $start->addMinutes(8), 200, 1800, cause: 'User-Request');
        $this->record($router, 'Stop', $start->addMinutes(8), 200, 1800, cause: 'User-Request');
        $this->record($router, 'Interim-Update', $start->addMinutes(9), 300, 3000);

        $session->refresh();
        $this->assertFalse($session->isOnline());
        $this->assertSame('User-Request', $session->terminate_cause);
        $this->assertSame(2000, $session->totalBytes());

        $subscriber->refresh();
        $this->assertSame(2000, $subscriber->data_used_bytes);
        $this->assertTrue($subscriber->last_online_at->equalTo($start->addMinutes(8)));
    }

    public function test_a_stop_without_a_start_and_an_unknown_user_are_kept(): void
    {
        [, $router, $subscriber] = $this->isp();

        $session = $this->record($router, 'Stop', CarbonImmutable::now(), 10, 20);
        $this->assertFalse($session->isOnline());
        $this->assertSame(30, $subscriber->fresh()->data_used_bytes);

        $unknown = $this->record($router, 'Start', CarbonImmutable::now(), key: 'other', username: 'ghost');
        $this->assertNull($unknown->subscriber_id);

        $this->expectException(InvalidArgumentException::class);
        $this->record($router, 'Nonsense', CarbonImmutable::now());
    }

    public function test_a_reconnect_from_the_same_device_replaces_the_old_session(): void
    {
        [, $router, $subscriber] = $this->isp();
        $now = CarbonImmutable::now();

        $old = $this->record($router, 'Start', $now->subMinute(), key: 'old');
        $new = $this->record($router, 'Start', $now, key: 'new');

        $this->assertSame(NetworkSession::REPLACED, $old->fresh()->terminate_cause);
        $this->assertTrue($new->isOnline());

        $this->record($router, 'Stop', $now, 5, 5, key: 'old', cause: 'Lost-Carrier');
        $this->assertSame('Lost-Carrier', $old->fresh()->terminate_cause);
        $this->assertSame(10, $subscriber->fresh()->data_used_bytes);

        app(SessionAccounting::class)->record(new AccountingUpdate($router, 'Start', 'reused', 'acct-new', 'alice', $now->addMinute()));
        $this->assertSame(NetworkSession::REPLACED, $new->fresh()->terminate_cause);
    }

    public function test_stale_sessions_are_closed_and_can_resume(): void
    {
        $this->freezeSecond();
        [, $router, $subscriber] = $this->isp();
        $now = CarbonImmutable::now();

        $stale = $this->record($router, 'Interim-Update', $now->subMinutes(21), 10, 10, key: 'stale', mac: null);
        $fresh = $this->record($router, 'Interim-Update', $now->subMinutes(19), 10, 10, key: 'fresh', mac: null);

        $accounting = app(SessionAccounting::class);
        $this->assertSame(1, $accounting->closeStale());
        $this->assertSame(0, $accounting->closeStale());

        $this->assertSame(NetworkSession::STALE, $stale->fresh()->terminate_cause);
        $this->assertTrue($fresh->fresh()->isOnline());
        $this->assertSame(1, AuditLog::query()->where('action', 'radius.stale_sessions_closed')->count());

        $resumed = $this->record($router, 'Interim-Update', $now, 20, 20, key: 'stale', mac: null);
        $this->assertTrue($resumed->isOnline());
        $this->assertSame(60, $subscriber->fresh()->data_used_bytes);
    }

    public function test_cleanup_is_scheduled_every_minute_and_covers_each_account(): void
    {
        $event = collect(app(Schedule::class)->events())->firstWhere('description', 'radius:close-stale-sessions');
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);

        [$first, $router] = $this->isp('First');
        $this->record($router, 'Start', CarbonImmutable::now()->subHour());
        [$second, $otherRouter] = $this->isp('Second');
        $this->record($otherRouter, 'Start', CarbonImmutable::now()->subHour());

        $tenant = app(TenantContext::class);
        $tenant->set(null);
        CloseStaleSessions::dispatchSync();

        foreach ([$first, $second] as $account) {
            $tenant->set($account);
            $this->assertSame(0, NetworkSession::query()->online()->count());
            $this->assertSame(1, NetworkSession::query()->count());
        }
    }

    public function test_a_subscriber_who_uses_up_the_data_cap_is_disconnected(): void
    {
        [, $router, $subscriber] = $this->isp();
        $subscriber->package->update(['data_cap_bytes' => 100]);

        $this->mock(SessionController::class)
            ->shouldReceive('disconnectSubscriber')
            ->once()
            ->withArgs(fn (Subscriber $target) => $target->is($subscriber));

        $this->record($router, 'Interim-Update', CarbonImmutable::now(), 20, 30);
        $this->record($router, 'Interim-Update', CarbonImmutable::now(), 40, 70);
    }

    public function test_accounting_stays_inside_the_routers_account(): void
    {
        [$first, $router, $subscriber] = $this->isp('First');
        [, $otherRouter, $otherSubscriber] = $this->isp('Second');

        $this->record($otherRouter, 'Interim-Update', CarbonImmutable::now(), 100, 100);
        $this->assertSame(200, $otherSubscriber->fresh()->data_used_bytes);

        app(TenantContext::class)->set($first);
        $this->assertSame(0, $subscriber->fresh()->data_used_bytes);
        $this->assertSame(0, NetworkSession::query()->count());
        $this->assertSame(0, app(SessionAccounting::class)->closeStale());
        $this->record($router, 'Start', CarbonImmutable::now());
        $this->assertSame(1, NetworkSession::query()->count());

        $this->expectException(MissingTenantException::class);
        $this->record($otherRouter, 'Start', CarbonImmutable::now());
    }

    private function record(MikrotikDevice $router, string $status, CarbonImmutable $at, int $up = 0, int $down = 0, string $key = 'key-1', ?string $cause = null, string $username = 'alice', ?string $mac = 'AA:BB:CC:DD:EE:FF'): NetworkSession
    {
        return app(SessionAccounting::class)->record(new AccountingUpdate(
            router: $router,
            statusType: $status,
            sessionKey: $key,
            acctSessionId: 'acct-'.$key,
            username: $username,
            occurredAt: $at,
            uploadBytes: $up,
            downloadBytes: $down,
            framedIp: '10.10.0.5',
            macAddress: $mac,
            serviceType: 'Framed-User',
            terminateCause: $cause,
        ));
    }
}
