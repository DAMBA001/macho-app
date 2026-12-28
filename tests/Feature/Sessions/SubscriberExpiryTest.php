<?php

namespace Tests\Feature\Sessions;

use App\Contracts\SubscriberService;
use App\Enums\SubscriberStatus;
use App\Events\SubscriberExpired;
use App\Jobs\Sessions\ExpireSubscribers;
use App\Jobs\Sessions\ResumePausedSubscribers;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\MikrotikDevice;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class SubscriberExpiryTest extends TestCase
{
    use BuildsSessions, RefreshDatabase;

    private Account $account;

    private MikrotikDevice $router;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = $this->account();
        $this->router = $this->router($this->account);
        Event::fake([SubscriberExpired::class]);
    }

    public function test_jobs_are_scheduled_every_minute(): void
    {
        $events = collect(app(Schedule::class)->events())->keyBy('description');

        foreach (['sessions:expire-subscribers', 'sessions:resume-paused-subscribers'] as $name) {
            $this->assertSame('* * * * *', $events[$name]->expression);
            $this->assertTrue($events[$name]->withoutOverlapping);
        }
    }

    public function test_expiry_disconnects_and_announces_once(): void
    {
        $subscriber = $this->subscriber($this->account, ['expires_at' => now()->subMinutes(5)]);
        $session = $this->online($this->router, $subscriber);
        $active = $this->online($this->router, $this->subscriber($this->account));

        $this->expire();
        $this->expire();

        $this->assertNotNull($this->reload($session->id)->stopped_at);
        $this->assertNull($this->reload($active->id)->stopped_at);
        Event::assertDispatchedTimes(SubscriberExpired::class, 1);
        Event::assertDispatched(SubscriberExpired::class, fn ($event) => $event->subscriber->is($subscriber));
        $this->assertSame(1, DB::table('subscriber_expirations')->where('subscriber_id', $subscriber->id)->count());

        $this->tenant($this->account);
        $this->assertSame(1, AuditLog::query()->where('action', 'subscriber.expired')->count());
    }

    public function test_a_later_expiry_is_announced_again(): void
    {
        $subscriber = $this->subscriber($this->account, ['expires_at' => now()->subMinutes(5)]);
        $this->expire();

        $this->tenant($this->account);
        $subscriber->forceFill(['expires_at' => now()->addHour()])->save();
        $this->tenant(null);

        $this->expire();
        Event::assertDispatchedTimes(SubscriberExpired::class, 1);

        $this->travel(2)->hours();
        $this->expire();
        Event::assertDispatchedTimes(SubscriberExpired::class, 2);
    }

    public function test_respects_grace_and_skips_paused_and_new_subscribers(): void
    {
        $graced = $this->subscriber($this->account, ['expires_at' => now()->subHour(), 'grace_until' => now()->addHour()]);
        $session = $this->online($this->router, $graced);
        $this->subscriber($this->account, ['expires_at' => now()->subHour(), 'status' => SubscriberStatus::Paused, 'paused_at' => now()->subDay()]);
        $now = now()->startOfSecond();
        $this->subscriber($this->account, ['expires_at' => $now, 'created_at' => $now]);
        $this->subscriber($this->account, ['expires_at' => null]);

        $this->expire();

        $this->assertNull($this->reload($session->id)->stopped_at);
        Event::assertNotDispatched(SubscriberExpired::class);

        $this->travel(2)->hours();
        $this->expire();

        $this->assertNotNull($this->reload($session->id)->stopped_at);
        Event::assertDispatchedTimes(SubscriberExpired::class, 1);
    }

    public function test_old_expiries_are_cut_off_quietly(): void
    {
        $subscriber = $this->subscriber($this->account, ['expires_at' => now()->subDays(3)]);
        $session = $this->online($this->router, $subscriber);

        $this->expire();

        $this->assertNotNull($this->reload($session->id)->stopped_at);
        Event::assertNotDispatched(SubscriberExpired::class);
    }

    public function test_failed_disconnects_are_retried(): void
    {
        $subscriber = $this->subscriber($this->account, ['expires_at' => now()->subMinute()]);
        $session = $this->online($this->router, $subscriber);
        $blocked = $this->online($this->router, $this->subscriber($this->account, ['status' => SubscriberStatus::Blocked]));

        $this->transport()->offline = true;
        $this->expire();

        $this->assertCount(1, $this->transport()->requests);
        Event::assertDispatchedTimes(SubscriberExpired::class, 1);

        $this->transport()->offline = false;
        $this->expire();

        $this->assertNotNull($this->reload($session->id)->stopped_at);
        $this->assertNotNull($this->reload($blocked->id)->stopped_at);
        Event::assertDispatchedTimes(SubscriberExpired::class, 1);
    }

    public function test_each_account_gets_its_own_job(): void
    {
        $other = $this->account('Other');
        $this->subscriber($this->account, ['expires_at' => now()->subMinute()]);
        $this->subscriber($other, ['expires_at' => now()->subMinute()]);
        $this->subscriber($this->account('Quiet'));

        Queue::fake();
        ExpireSubscribers::dispatchAll(app(TenantContext::class));

        Queue::assertPushed(ExpireSubscribers::class, 2);
        Queue::assertPushedOn('network', ExpireSubscribers::class, fn ($job) => $job->accountId === $other->id);
    }

    public function test_a_job_only_touches_its_own_account(): void
    {
        $other = $this->account('Other');
        $session = $this->online($this->router($other, 'Other Router'), $this->subscriber($other, ['expires_at' => now()->subMinute()]));

        ExpireSubscribers::dispatchSync($this->account->id);

        $this->assertNull($this->reload($session->id)->stopped_at);
        Event::assertNotDispatched(SubscriberExpired::class);
    }

    public function test_resumes_subscribers_whose_pause_has_ended(): void
    {
        $due = $this->subscriber($this->account, ['status' => SubscriberStatus::Paused, 'paused_at' => now()->subDay(), 'paused_until' => now()->subMinute()]);
        $this->subscriber($this->account, ['status' => SubscriberStatus::Paused, 'paused_at' => now()->subDay(), 'paused_until' => now()->addDay()]);
        $this->subscriber($this->account, ['status' => SubscriberStatus::Paused, 'paused_at' => now()->subDay()]);

        $service = Mockery::mock(SubscriberService::class);
        $service->shouldReceive('resume')->once()->with(Mockery::on(fn (Subscriber $subscriber) => $subscriber->is($due)
            && app(TenantContext::class)->id() === $this->account->id));
        $this->app->instance(SubscriberService::class, $service);

        ResumePausedSubscribers::dispatchAll(app(TenantContext::class));

        $this->assertNull(app(TenantContext::class)->id());
        $this->tenant($this->account);
        $this->assertTrue(AuditLog::query()->where('action', 'subscriber.pause_ended')->where('subject_id', $due->id)->exists());
    }

    private function expire(): void
    {
        ExpireSubscribers::dispatchAll(app(TenantContext::class));
    }
}
