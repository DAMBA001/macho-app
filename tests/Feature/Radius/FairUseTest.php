<?php

namespace Tests\Feature\Radius;

use App\Contracts\AccessAuthorizer;
use App\Contracts\SessionAccounting;
use App\Contracts\SessionController;
use App\Contracts\SubscriberService;
use App\Data\AccessDecision;
use App\Data\AccessRequest;
use App\Data\AccountingUpdate;
use App\Enums\AccessDenialReason;
use App\Enums\ServiceExtensionReason;
use App\Jobs\Radius\FairUseDisconnect;
use App\Models\AuditLog;
use App\Models\MikrotikDevice;
use App\Models\NetworkSession;
use App\Models\Package;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class FairUseTest extends TestCase
{
    use BuildsRadius, RefreshDatabase;

    public function test_a_blocking_policy_refuses_login_at_the_limit(): void
    {
        [, $router, $subscriber] = $this->isp(subscriber: ['data_used_bytes' => 999]);
        $subscriber->package->update(['fup_limit_bytes' => 1000, 'fup_action' => 'block']);

        $this->assertTrue($this->login($router)->accepted);

        $subscriber->update(['data_used_bytes' => 1000]);
        $decision = $this->login($router);
        $this->assertFalse($decision->accepted);
        $this->assertSame(AccessDenialReason::DataExhausted, $decision->reason);
    }

    public function test_a_throttling_policy_lowers_the_speed_and_drops_burst(): void
    {
        [, $router, $subscriber] = $this->isp(subscriber: ['data_used_bytes' => 500]);
        $subscriber->package->update([
            'burst_upload_kbps' => 8000, 'burst_download_kbps' => 15000, 'burst_seconds' => 10,
            'fup_limit_bytes' => 1000, 'fup_action' => 'throttle', 'fup_download_kbps' => 1000, 'fup_upload_kbps' => 512,
        ]);

        $this->assertStringStartsWith('5000k/10000k ', $this->login($router)->attributes['Mikrotik-Rate-Limit']);

        $subscriber->update(['data_used_bytes' => 1500]);
        $decision = $this->login($router);
        $this->assertTrue($decision->accepted);
        $this->assertSame('512k/1000k', $decision->attributes['Mikrotik-Rate-Limit']);
    }

    public function test_crossing_the_limit_disconnects_once(): void
    {
        [, $router, $subscriber] = $this->isp();
        $subscriber->package->update(['fup_limit_bytes' => 100, 'fup_action' => 'throttle', 'fup_download_kbps' => 1000, 'fup_upload_kbps' => 500]);

        $this->mock(SessionController::class)
            ->shouldReceive('disconnect')
            ->once()
            ->withArgs(fn (NetworkSession $session) => (int) $session->subscriber_id === (int) $subscriber->id);

        $now = CarbonImmutable::now();
        $this->record($router, 'Interim-Update', $now, 50);
        $this->record($router, 'Interim-Update', $now->addMinute(), 120);
        $this->record($router, 'Interim-Update', $now->addMinutes(2), 200);

        $log = AuditLog::query()->where('action', 'radius.fair_use_disconnect')->sole();
        $this->assertSame('throttle', $log->context['action']);
    }

    public function test_a_stop_that_crosses_the_limit_ends_the_other_open_sessions(): void
    {
        [, $router, $subscriber] = $this->isp();
        $subscriber->package->update(['fup_limit_bytes' => 100, 'fup_action' => 'block', 'device_limit' => 2]);
        Queue::fake();

        $now = CarbonImmutable::now();
        $this->record($router, 'Start', $now, 0, 'one');
        $other = $this->record($router, 'Start', $now, 0, 'two');
        $this->record($router, 'Stop', $now->addMinute(), 150, 'one');

        Queue::assertPushed(FairUseDisconnect::class, fn (FairUseDisconnect $job) => $job->sessionIds === [(int) $other->id]);
    }

    public function test_renewing_a_throttled_subscriber_reconnects_them(): void
    {
        [, $router, $subscriber] = $this->isp(subscriber: ['data_used_bytes' => 200]);
        $package = $subscriber->package;
        $package->update(['fup_limit_bytes' => 100, 'fup_action' => 'throttle', 'fup_download_kbps' => 1000, 'fup_upload_kbps' => 500]);
        $session = $this->record($router, 'Start', CarbonImmutable::now(), 0);
        Queue::fake();

        app(SubscriberService::class)->renew($subscriber, $package, ServiceExtensionReason::Manual);

        Queue::assertPushed(FairUseDisconnect::class, fn (FairUseDisconnect $job) => $job->reason === FairUseDisconnect::LIFTED && $job->sessionIds === [(int) $session->id]);
    }

    public function test_moving_onto_a_package_over_its_limit_disconnects(): void
    {
        [, $router, $subscriber] = $this->isp(subscriber: ['data_used_bytes' => 200]);
        $limited = Package::factory()->create(['fup_limit_bytes' => 100, 'fup_action' => 'block']);
        $this->record($router, 'Start', CarbonImmutable::now(), 0);
        Queue::fake();

        app(SubscriberService::class)->update($subscriber, ['package_id' => $limited->id]);

        Queue::assertPushed(FairUseDisconnect::class, fn (FairUseDisconnect $job) => $job->reason === FairUseDisconnect::LIMIT_REACHED);
    }

    public function test_the_job_skips_renewed_subscribers_and_other_accounts(): void
    {
        [$first, $router, $subscriber] = $this->isp('First', ['data_used_bytes' => 200]);
        $subscriber->package->update(['fup_limit_bytes' => 100, 'fup_action' => 'block']);
        $session = $this->record($router, 'Start', CarbonImmutable::now(), 0);
        [$second] = $this->isp('Second');

        $this->mock(SessionController::class)->shouldNotReceive('disconnect');

        app()->call([new FairUseDisconnect($second->id, $subscriber->id, [$session->id]), 'handle']);

        app(TenantContext::class)->runAs($first, fn () => $subscriber->update(['data_used_bytes' => 0]));
        app()->call([new FairUseDisconnect($first->id, $subscriber->id, [$session->id]), 'handle']);
    }

    private function login(MikrotikDevice $router): AccessDecision
    {
        return app(AccessAuthorizer::class)->authorize(new AccessRequest($router, 'alice', 'secret-pass', null, 'Framed-User'));
    }

    private function record(MikrotikDevice $router, string $status, CarbonImmutable $at, int $down, string $key = 'key-1'): NetworkSession
    {
        return app(SessionAccounting::class)->record(new AccountingUpdate(
            router: $router,
            statusType: $status,
            sessionKey: $key,
            acctSessionId: 'acct-'.$key,
            username: 'alice',
            occurredAt: $at,
            uploadBytes: 0,
            downloadBytes: $down,
            framedIp: '10.10.0.5',
            macAddress: null,
            serviceType: 'Framed-User',
            terminateCause: null,
        ));
    }
}
