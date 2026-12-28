<?php

namespace Tests\Feature\Subscribers;

use App\Contracts\SubscriberService;
use App\Enums\DurationUnit;
use App\Enums\ServiceExtensionReason;
use App\Events\PaymentReversed;
use App\Events\SubscriberAccessChanged;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Package;
use App\Models\Payment;
use App\Models\ServiceExtension;
use App\Models\Subscriber;
use App\Services\Subscribers\SubscriberManager;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class SubscriberRenewalTest extends TestCase
{
    use CreatesSubscriberAccount, RefreshDatabase;

    private Account $account;

    private SubscriberService $service;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = $this->account();
        $this->useTenant($this->account);
        $this->service = app(SubscriberService::class);
        $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00:00', 'UTC'));
        $this->package = Package::factory()->create(['duration_value' => 30, 'duration_unit' => DurationUnit::Day]);
    }

    public function test_renewal_resets_data_usage(): void
    {
        $subscriber = Subscriber::factory()->create([
            'package_id' => $this->package->id,
            'data_used_bytes' => 5_000_000,
            'usage_period_started_at' => now()->subMonth(),
        ]);
        $payment = $this->payment($subscriber);

        $this->service->renew($subscriber, $this->package, ServiceExtensionReason::Payment, $payment);

        $fresh = $subscriber->fresh();
        $this->assertSame(0, $fresh->data_used_bytes);
        $this->assertTrue($fresh->usage_period_started_at->equalTo(now()));

        $fresh->forceFill(['data_used_bytes' => 100])->save();
        $this->travel(1)->hours();
        $this->service->renew($fresh, $this->package, ServiceExtensionReason::Payment, $payment);

        $this->assertSame(100, $fresh->fresh()->data_used_bytes);
    }

    public function test_a_reversed_payment_removes_its_time_once(): void
    {
        $subscriber = Subscriber::factory()->create(['package_id' => $this->package->id, 'expires_at' => now()->addDays(5)]);
        $first = $this->payment($subscriber);
        $second = $this->payment($subscriber);

        $this->service->renew($subscriber, $this->package, ServiceExtensionReason::Payment, $first);
        $this->service->renew($subscriber, $this->package, ServiceExtensionReason::Payment, $second);
        $this->travel(2)->days();

        Event::fake([SubscriberAccessChanged::class]);
        $this->useTenant(null);
        PaymentReversed::dispatch($first);
        PaymentReversed::dispatch($first);
        $this->useTenant($this->account);

        $reversal = ServiceExtension::query()->where('reason', ServiceExtensionReason::Reversal->value)->sole();
        $this->assertSame($first->id, (int) $reversal->source_id);
        $this->assertSame('2027-02-14 09:00:00', $subscriber->fresh()->expires_at->utc()->toDateTimeString());
        $this->assertTrue($reversal->new_expires_at->equalTo($subscriber->fresh()->expires_at));
        Event::assertDispatchedTimes(SubscriberAccessChanged::class, 1);
        $this->assertSame(1, AuditLog::query()->where('action', 'subscriber.payment_reversed')->count());
    }

    public function test_reversing_a_renewal_of_an_expired_subscriber_removes_only_the_added_period(): void
    {
        $subscriber = Subscriber::factory()->create(['package_id' => $this->package->id, 'expires_at' => now()->subDays(20)]);
        $payment = $this->payment($subscriber);

        $this->service->renew($subscriber, $this->package, ServiceExtensionReason::Payment, $payment);
        $this->travel(3)->days();
        PaymentReversed::dispatch($payment);

        $this->assertSame('2027-01-10 09:00:00', $subscriber->fresh()->expires_at->utc()->toDateTimeString());
        $this->assertFalse($subscriber->fresh()->hasAccess());
    }

    public function test_payments_that_did_not_renew_are_ignored(): void
    {
        $subscriber = Subscriber::factory()->create(['package_id' => $this->package->id]);
        $payment = $this->payment($subscriber);

        PaymentReversed::dispatch($payment);

        $this->assertSame(0, ServiceExtension::query()->count());
        $this->assertNull(app(SubscriberManager::class)->reversePayment($payment));
    }

    public function test_reversal_handles_deleted_and_unlimited_subscribers(): void
    {
        $deleted = Subscriber::factory()->create(['package_id' => $this->package->id]);
        $payment = $this->payment($deleted);
        $this->service->renew($deleted, $this->package, ServiceExtensionReason::Payment, $payment);
        $this->service->delete($deleted);

        PaymentReversed::dispatch($payment);
        $this->assertSame(1, ServiceExtension::query()->where('reason', 'reversal')->count());

        $unlimited = Subscriber::factory()->create(['package_id' => $this->package->id]);
        $other = $this->payment($unlimited);
        $this->service->renew($unlimited, $this->package, ServiceExtensionReason::Payment, $other);
        $this->service->changeExpiry($unlimited, null, 'Office');

        PaymentReversed::dispatch($other);
        $this->assertNull($unlimited->fresh()->expires_at);
        $this->assertSame(2, ServiceExtension::query()->where('reason', 'reversal')->count());
    }

    public function test_reversal_refuses_another_accounts_payment(): void
    {
        $payment = $this->payment(Subscriber::factory()->create());
        $this->useTenant($this->account('Rival'));

        $this->expectException(ModelNotFoundException::class);
        app(SubscriberManager::class)->reversePayment($payment);
    }

    private function payment(Subscriber $subscriber): Payment
    {
        return Payment::factory()->confirmed()->create(['subscriber_id' => $subscriber->id]);
    }
}
