<?php

namespace Tests\Feature\Subscribers;

use App\Contracts\SubscriberService;
use App\Enums\ServiceExtensionReason;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Services\Subscribers\SubscriberManager;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriberGraceTest extends TestCase
{
    use CreatesSubscriberAccount, RefreshDatabase;

    private Account $account;

    private Package $package;

    private SubscriberService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00:00', 'UTC'));
        $this->account = $this->account();
        $this->useTenant($this->account);
        $this->package = Package::factory()->create(['grace_minutes' => 1440]);
        $this->service = app(SubscriberService::class);
    }

    public function test_new_expired_subscribers_get_grace_only_after_renewal(): void
    {
        $subscriber = $this->service->create(['type' => 'pppoe', 'name' => 'Ann', 'package_id' => $this->package->id]);
        $this->assertNull($subscriber->grace_until);
        $this->assertFalse($subscriber->hasAccess());

        $this->service->renew($subscriber, $this->package, ServiceExtensionReason::Manual);
        $this->assertGrace($subscriber, 1440);

        $log = AuditLog::query()->where('action', 'subscriber.renewed')->sole();
        $this->assertArrayHasKey('grace_until', $log->new_values);

        $started = $this->service->create(['type' => 'pppoe', 'name' => 'Ben', 'package_id' => $this->package->id, 'expires_at' => now()->addDays(3)]);
        $this->assertGrace($started, 1440);
    }

    public function test_every_expiry_move_moves_grace(): void
    {
        $subscriber = Subscriber::factory()->create(['package_id' => $this->package->id, 'expires_at' => now()->addDays(5)]);

        $this->service->compensate($subscriber, 60, 'Outage');
        $this->assertGrace($subscriber, 1440);

        $this->service->changeExpiry($subscriber, now()->addDays(10), 'Correction');
        $this->assertGrace($subscriber, 1440);

        $this->service->pause($subscriber);
        $this->travel(2)->hours();
        $this->service->resume($subscriber);
        $this->assertGrace($subscriber, 1440);

        $this->service->changeExpiry($subscriber, null, 'Unlimited');
        $this->assertNull($subscriber->fresh()->grace_until);
    }

    public function test_grace_is_cleared_when_the_package_has_none(): void
    {
        $plain = Package::factory()->create();
        $subscriber = Subscriber::factory()->create([
            'package_id' => $this->package->id,
            'expires_at' => now()->addDays(5),
            'grace_until' => now()->addDays(6),
        ]);

        $this->service->update($subscriber, ['package_id' => $plain->id]);
        $this->assertNull($subscriber->fresh()->grace_until);

        $this->service->update($subscriber, ['package_id' => $this->package->id]);
        $this->assertGrace($subscriber, 1440);

        $this->service->renew($subscriber, $plain, ServiceExtensionReason::Manual);
        $this->assertNull($subscriber->fresh()->grace_until);
    }

    public function test_reassigning_an_unpaid_subscriber_does_not_grant_grace(): void
    {
        $other = Package::factory()->create(['grace_minutes' => 600]);
        $subscriber = $this->service->create(['type' => 'pppoe', 'name' => 'Ann', 'package_id' => $this->package->id]);

        $this->service->update($subscriber, ['package_id' => $other->id]);
        $this->assertNull($subscriber->fresh()->grace_until);
    }

    public function test_hotspot_subscribers_get_no_grace(): void
    {
        $hotspot = Package::factory()->hotspot()->create(['grace_minutes' => 60]);
        $subscriber = Subscriber::factory()->hotspot()->create(['package_id' => $hotspot->id]);

        $this->service->renew($subscriber, $hotspot, ServiceExtensionReason::Manual);
        $this->assertNull($subscriber->fresh()->grace_until);
    }

    public function test_reversals_move_grace_and_do_not_revive_a_first_activation(): void
    {
        $manager = app(SubscriberManager::class);

        $new = $this->service->create(['type' => 'pppoe', 'name' => 'Ann', 'package_id' => $this->package->id]);
        $payment = Payment::factory()->confirmed()->create(['subscriber_id' => $new->id]);
        $this->service->renew($new, $this->package, ServiceExtensionReason::Payment, $payment);
        $manager->reversePayment($payment);
        $this->assertNull($new->fresh()->grace_until);
        $this->assertFalse($new->fresh()->hasAccess());

        $existing = Subscriber::factory()->create(['package_id' => $this->package->id, 'expires_at' => now()->addDays(5)]);
        $payment = Payment::factory()->confirmed()->create(['subscriber_id' => $existing->id]);
        $this->service->renew($existing, $this->package, ServiceExtensionReason::Payment, $payment);
        $manager->reversePayment($payment);
        $this->assertGrace($existing, 1440);
    }

    public function test_the_subscriber_page_shows_grace(): void
    {
        $subscriber = Subscriber::factory()->create([
            'package_id' => $this->package->id,
            'expires_at' => now()->subHour(),
            'grace_until' => now()->addHours(23),
        ]);

        $this->actingAs($this->member($this->account))->get(route('subscribers.show', $subscriber))
            ->assertOk()->assertSee('Grace until')->assertSee('In grace');

        $foreign = app(TenantContext::class)->runAs($this->account('Rival'), fn () => Subscriber::factory()->create());
        $this->get(route('subscribers.show', $foreign))->assertNotFound();
    }

    private function assertGrace(Subscriber $subscriber, int $minutes): void
    {
        $fresh = $subscriber->fresh();
        $this->assertNotNull($fresh->grace_until);
        $this->assertTrue($fresh->grace_until->equalTo($fresh->expires_at->addMinutes($minutes)));
    }
}
