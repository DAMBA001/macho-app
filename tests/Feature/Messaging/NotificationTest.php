<?php

namespace Tests\Feature\Messaging;

use App\Contracts\Messenger;
use App\Enums\DurationUnit;
use App\Enums\MessageEvent;
use App\Enums\SubscriberStatus;
use App\Events\InvoiceIssued;
use App\Events\PaymentConfirmed;
use App\Events\SubscriberExpired;
use App\Events\VoucherRedeemed;
use App\Jobs\Messaging\SendExpiryReminders;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\MessageTemplate;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use CreatesMessagingAccount, RefreshDatabase;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();

        config(['messaging.africastalking.api_key' => null]);
        $this->account = $this->account();
    }

    private function payment(Account $account, array $attributes = []): Payment
    {
        return app(TenantContext::class)->runAs($account, fn () => Payment::factory()->confirmed()->create($attributes + ['account_id' => $account->id]));
    }

    private function voucher(Account $account): Voucher
    {
        return app(TenantContext::class)->runAs($account, function () use ($account) {
            $package = Package::factory()->hotspot()->create(['account_id' => $account->id, 'name' => 'Day Pass']);
            $batch = VoucherBatch::query()->create(['package_id' => $package->id, 'name' => 'Batch', 'quantity' => 1, 'unit_price_minor' => 1000, 'currency' => 'UGX']);

            return Voucher::query()->create(['voucher_batch_id' => $batch->id, 'package_id' => $package->id, 'code' => 'VOUCH123', 'status' => 'redeemed']);
        });
    }

    private function remind(): void
    {
        SendExpiryReminders::dispatchAll(app(TenantContext::class));
    }

    public function test_each_listener_is_registered_once(): void
    {
        foreach ([PaymentConfirmed::class, VoucherRedeemed::class, SubscriberExpired::class, InvoiceIssued::class] as $event) {
            $listeners = collect(Event::getRawListeners()[$event] ?? [])
                ->filter(fn ($listener) => str_contains(is_array($listener) ? (string) $listener[0] : (is_string($listener) ? $listener : ''), 'Listeners\\Messaging'));

            $this->assertCount(1, $listeners, $event);
        }
    }

    public function test_payment_confirmation_sends_one_receipt(): void
    {
        $subscriber = $this->subscriber($this->account);
        $payment = $this->payment($this->account, ['subscriber_id' => $subscriber->id, 'amount_minor' => 20000]);

        PaymentConfirmed::dispatch($payment);
        PaymentConfirmed::dispatch($payment);

        $messages = $this->messages($this->account);
        $this->assertCount(1, $messages);
        $this->assertSame('payment_received', $messages[0]->event);
        $this->assertStringContainsString('UGX 20,000', $messages[0]->body);
    }

    public function test_listeners_use_the_event_account(): void
    {
        $other = $this->account('Other');
        $subscriber = $this->subscriber($this->account);
        $payment = $this->payment($this->account, ['subscriber_id' => $subscriber->id]);

        $this->useTenant($other);
        PaymentConfirmed::dispatch($payment);

        $this->assertCount(1, $this->messages($this->account));
        $this->assertCount(0, $this->messages($other));
        $this->assertSame($other->id, app(TenantContext::class)->id());
    }

    public function test_payments_without_a_subscriber_are_ignored(): void
    {
        PaymentConfirmed::dispatch($this->payment($this->account));

        $this->assertCount(0, $this->messages($this->account));
    }

    public function test_voucher_redemption_sends_the_voucher_message(): void
    {
        $subscriber = $this->subscriber($this->account);
        $voucher = $this->voucher($this->account);

        VoucherRedeemed::dispatch($voucher, $subscriber);
        VoucherRedeemed::dispatch($voucher, $subscriber);

        $messages = $this->messages($this->account);
        $this->assertCount(1, $messages);
        $this->assertSame('voucher_issued', $messages[0]->event);
        $this->assertStringContainsString('VOUCH123', $messages[0]->body);
        $this->assertStringContainsString('Day Pass', $messages[0]->body);
    }

    public function test_vouchers_are_not_sent_across_accounts(): void
    {
        $other = $this->account('Other');
        VoucherRedeemed::dispatch($this->voucher($this->account), $this->subscriber($other));

        $this->assertCount(0, $this->messages($this->account));
        $this->assertCount(0, $this->messages($other));
    }

    public function test_an_issued_invoice_sends_one_message(): void
    {
        $this->account->update(['timezone' => 'Africa/Kampala']);
        $subscriber = $this->subscriber($this->account);
        $invoice = app(TenantContext::class)->runAs($this->account, fn () => Invoice::factory()->create([
            'account_id' => $this->account->id,
            'subscriber_id' => $subscriber->id,
            'number' => 'INV-000042',
            'total_minor' => 59000,
            'due_at' => '2027-01-05 09:00:00',
        ]));

        $other = $this->account('Other');
        $this->useTenant($other);
        InvoiceIssued::dispatch($invoice);
        InvoiceIssued::dispatch($invoice);

        $message = $this->messages($this->account)->sole();
        $this->assertSame('invoice_issued', $message->event);
        $this->assertSame("invoice_issued:{$invoice->id}", $message->dedupe_key);
        $this->assertStringContainsString('INV-000042', $message->body);
        $this->assertStringContainsString('UGX 59,000', $message->body);
        $this->assertStringContainsString('5 Jan 2027 12:00', $message->body);
        $this->assertCount(0, $this->messages($other));
    }

    public function test_invoices_without_a_subscriber_are_ignored(): void
    {
        InvoiceIssued::dispatch(app(TenantContext::class)->runAs($this->account, fn () => Invoice::factory()->create(['account_id' => $this->account->id])));

        $this->assertCount(0, $this->messages($this->account));
    }

    public function test_expiry_sends_one_message_per_expiry(): void
    {
        $subscriber = $this->subscriber($this->account, ['expires_at' => now()->subMinute()]);

        SubscriberExpired::dispatch($subscriber);
        SubscriberExpired::dispatch($subscriber);

        $messages = $this->messages($this->account);
        $this->assertCount(1, $messages);
        $this->assertSame('expired', $messages[0]->event);
    }

    public function test_renewed_subscribers_get_no_expiry_message(): void
    {
        SubscriberExpired::dispatch($this->subscriber($this->account));

        $this->assertCount(0, $this->messages($this->account));
    }

    public function test_messaging_failures_do_not_break_the_event(): void
    {
        $subscriber = $this->subscriber($this->account);
        $payment = $this->payment($this->account, ['subscriber_id' => $subscriber->id]);

        $this->mock(Messenger::class, fn (Mockery\MockInterface $mock) => $mock->shouldReceive('notify')->once()->andThrow(new RuntimeException('down')));

        PaymentConfirmed::dispatch($payment);

        $this->assertCount(0, $this->messages($this->account));
    }

    public function test_listeners_skip_when_sms_is_unavailable(): void
    {
        $subscriber = $this->subscriber($this->account);
        $payment = $this->payment($this->account, ['subscriber_id' => $subscriber->id]);
        $this->app['env'] = 'production';

        PaymentConfirmed::dispatch($payment);

        $this->assertCount(0, $this->messages($this->account));
    }

    public function test_reminders_are_scheduled(): void
    {
        $event = collect(app(Schedule::class)->events())->firstWhere('description', 'messaging:expiry-reminders');

        $this->assertNotNull($event);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_reminders_follow_the_account_setting(): void
    {
        $this->account->update(['settings' => ['reminder_hours' => 6]]);
        $soon = $this->subscriber($this->account, ['expires_at' => now()->addHours(5)]);
        $this->subscriber($this->account, ['expires_at' => now()->addHours(7)]);
        $this->subscriber($this->account, ['expires_at' => now()->subHour()]);
        $this->subscriber($this->account, ['expires_at' => now()->addHours(2), 'status' => SubscriberStatus::Paused]);
        $this->subscriber($this->account, ['expires_at' => now()->addHours(2), 'phone' => null]);

        $other = $this->account('Other');
        $this->subscriber($other, ['expires_at' => now()->addHours(20)]);

        $this->remind();
        $this->remind();

        $messages = $this->messages($this->account);
        $this->assertCount(1, $messages);
        $this->assertSame($soon->id, $messages[0]->subscriber_id);
        $this->assertSame('expiry_reminder', $messages[0]->event);
        $this->assertCount(1, $this->messages($other));
    }

    public function test_reminders_repeat_for_a_new_expiry(): void
    {
        $subscriber = $this->subscriber($this->account, ['expires_at' => now()->addHours(2)]);
        $this->remind();

        app(TenantContext::class)->runAs($this->account, fn () => $subscriber->update(['expires_at' => now()->addHours(10)]));
        $this->remind();

        $this->assertCount(2, $this->messages($this->account));
    }

    public function test_reminders_can_be_turned_off(): void
    {
        $this->account->update(['settings' => ['reminder_hours' => 0]]);
        $this->subscriber($this->account, ['expires_at' => now()->addHour()]);
        $this->remind();
        $this->assertCount(0, $this->messages($this->account));

        $this->account->update(['settings' => ['reminder_hours' => 24]]);
        app(TenantContext::class)->runAs($this->account, fn () => MessageTemplate::query()->create(['event' => MessageEvent::ExpiryReminder->value, 'body' => 'x', 'is_enabled' => false]));
        $this->remind();
        $this->assertCount(0, $this->messages($this->account));
    }

    public function test_short_packages_get_no_reminder(): void
    {
        $package = app(TenantContext::class)->runAs($this->account, fn () => Package::factory()->create(['account_id' => $this->account->id, 'duration_value' => 2, 'duration_unit' => DurationUnit::Hour]));
        $this->subscriber($this->account, ['package_id' => $package->id, 'expires_at' => now()->addHour()]);

        $this->remind();

        $this->assertCount(0, $this->messages($this->account));
    }

    public function test_reminder_jobs_run_on_the_messaging_queue(): void
    {
        $this->subscriber($this->account, ['expires_at' => now()->addHour()]);
        Queue::fake();

        $this->remind();

        Queue::assertPushedOn('messaging', SendExpiryReminders::class);
    }
}
