<?php

namespace Tests\Feature\Sessions;

use App\Enums\ServiceExtensionReason;
use App\Enums\SubscriberStatus;
use App\Events\SubscriberAccessChanged;
use App\Jobs\Sessions\DisconnectSubscriberSessions;
use App\Listeners\Sessions\DisconnectOnAccessChange;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\NetworkSession;
use App\Models\Package;
use App\Models\ServiceExtension;
use App\Models\Subscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AccessChangeTest extends TestCase
{
    use BuildsSessions, RefreshDatabase;

    private Account $account;

    private MikrotikDevice $router;

    private Subscriber $subscriber;

    private NetworkSession $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = $this->account();
        $this->router = $this->router($this->account);
        $this->subscriber = $this->subscriber($this->account);
        $this->session = $this->online($this->router, $this->subscriber);
        $this->tenant($this->account);
    }

    public function test_the_listener_is_registered_once(): void
    {
        $listeners = collect(Event::getRawListeners()[SubscriberAccessChanged::class] ?? [])
            ->filter(fn ($listener) => str_contains(is_array($listener) ? implode('@', $listener) : (string) (is_string($listener) ? $listener : ''), DisconnectOnAccessChange::class));

        $this->assertCount(1, $listeners);
    }

    public function test_removed_access_disconnects(): void
    {
        $this->change(['status' => SubscriberStatus::Blocked]);

        $this->assertDisconnected();
    }

    public function test_deleted_subscribers_are_disconnected(): void
    {
        $this->subscriber->delete();
        SubscriberAccessChanged::dispatch($this->subscriber);

        $this->assertDisconnected();
    }

    public function test_reduced_expiry_disconnects(): void
    {
        $this->change(['expires_at' => now()->addDay()]);

        $this->assertDisconnected();
    }

    public function test_reduced_grace_disconnects(): void
    {
        $this->subscriber->forceFill(['grace_until' => now()->addMonths(2)])->save();
        $this->subscriber->refresh();

        $this->change(['grace_until' => null]);

        $this->assertDisconnected();
    }

    public function test_changed_credentials_disconnect(): void
    {
        $this->change(['access_password' => 'another-pass']);

        $this->assertDisconnected();
    }

    public function test_a_downgrade_disconnects(): void
    {
        $smaller = Package::factory()->create(['account_id' => $this->account->id, 'download_kbps' => 2000]);

        $this->change(['package_id' => $smaller->id]);

        $this->assertDisconnected();
    }

    public function test_moving_to_another_router_disconnects(): void
    {
        $this->change(['mikrotik_device_id' => $this->router($this->account, 'Second')->id]);

        $this->assertDisconnected();
    }

    public function test_a_renewal_leaves_sessions_alone(): void
    {
        $this->change(['expires_at' => now()->addMonths(2)]);

        $this->assertSame([], $this->transport()->requests);
    }

    public function test_an_upgrade_leaves_sessions_alone(): void
    {
        $larger = Package::factory()->create(['account_id' => $this->account->id, 'download_kbps' => 20000]);

        $this->change(['package_id' => $larger->id, 'expires_at' => now()->addMonths(2)]);

        $this->assertSame([], $this->transport()->requests);
    }

    public function test_restored_access_leaves_sessions_alone(): void
    {
        $this->subscriber->forceFill(['status' => SubscriberStatus::Paused])->save();
        $this->subscriber->refresh();

        $this->change(['status' => SubscriberStatus::Active]);

        $this->assertSame([], $this->transport()->requests);
    }

    public function test_a_reduction_is_found_without_change_details(): void
    {
        ServiceExtension::query()->create([
            'account_id' => $this->account->id,
            'subscriber_id' => $this->subscriber->id,
            'package_id' => $this->subscriber->package_id,
            'reason' => ServiceExtensionReason::Reversal,
            'previous_expires_at' => now()->addMonths(2),
            'new_expires_at' => $this->subscriber->expires_at,
        ]);

        SubscriberAccessChanged::dispatch($this->subscriber->fresh());

        $this->assertDisconnected();
    }

    public function test_works_without_an_active_tenant(): void
    {
        $this->subscriber->forceFill(['status' => SubscriberStatus::Paused])->save();
        $this->tenant(null);

        SubscriberAccessChanged::dispatch($this->subscriber);

        $this->assertDisconnected();
    }

    public function test_a_queued_disconnect_spares_renewed_and_new_sessions(): void
    {
        Queue::fake();
        $this->change(['status' => SubscriberStatus::Blocked]);

        $job = Queue::pushed(DisconnectSubscriberSessions::class)->first();
        $this->assertSame([$this->session->id], $job->sessionIds);
        $this->assertSame('network', $job->queue);

        $this->subscriber->forceFill(['status' => SubscriberStatus::Active])->save();
        app()->call([$job, 'handle']);
        $this->assertNull($this->reload($this->session->id)->stopped_at);

        $later = $this->online($this->router, $this->subscriber);
        $this->subscriber->forceFill(['status' => SubscriberStatus::Blocked])->save();
        app()->call([$job, 'handle']);

        $this->assertDisconnected();
        $this->assertNull($this->reload($later->id)->stopped_at);
    }

    public function test_a_failed_disconnect_does_not_break_the_change(): void
    {
        $this->transport()->offline = true;

        $this->change(['status' => SubscriberStatus::Blocked]);

        $this->assertNull($this->reload($this->session->id)->stopped_at);
    }

    private function change(array $attributes): void
    {
        $this->subscriber->forceFill($attributes)->save();
        SubscriberAccessChanged::dispatch($this->subscriber);
    }

    private function assertDisconnected(): void
    {
        $this->assertNotNull($this->reload($this->session->id)->stopped_at);
    }
}
