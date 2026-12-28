<?php

namespace Tests\Feature\Payments;

use App\Contracts\InvoiceService;
use App\Contracts\Ledger;
use App\Contracts\PaymentService;
use App\Data\GatewayResult;
use App\Enums\LedgerEntryType;
use App\Enums\PackageStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\ServiceExtensionReason;
use App\Events\PaymentConfirmed;
use App\Events\PaymentFailed;
use App\Events\PaymentReversed;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Models\ServiceExtension;
use App\Services\Payments\DatabaseLedger;
use App\Services\Payments\Gateways\IotecGateway;
use App\Services\Payments\Gateways\SimulatorGateway;
use App\Services\Payments\PaymentException;
use App\Services\Payments\PaymentManager;
use App\Services\Payments\PaymentResultRejected;
use App\Support\Money;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PaymentServiceTest extends TestCase
{
    use CreatesPayments, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPayments();
    }

    private function confirmed(Payment $payment, ?Money $amount = null): GatewayResult
    {
        return new GatewayResult(PaymentStatus::Confirmed, $payment->provider_reference, amount: $amount ?? $payment->amount());
    }

    public function test_contracts_and_gateways_are_registered(): void
    {
        $this->assertInstanceOf(PaymentManager::class, app(PaymentService::class));
        $this->assertInstanceOf(DatabaseLedger::class, app(Ledger::class));
        $this->assertSame(IotecGateway::class, config('billing.payment_gateways.iotec'));
        $this->assertSame(SimulatorGateway::class, config('billing.payment_gateways.simulator'));
    }

    public function test_confirmation_posts_and_renews_once(): void
    {
        Event::fake([PaymentConfirmed::class]);
        $subscriber = $this->subscriber();
        $payment = $this->service()->initiate($this->request($subscriber));

        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertSame('simulator', $payment->provider);
        $this->assertSame($subscriber->package_id, $payment->package_id);
        $this->assertSame(0, LedgerEntry::query()->count());

        $this->subscriberService->shouldReceive('renew')->once()->withArgs(
            fn ($s, $p, $reason, $source) => $s->is($subscriber)
                && $p->id === $subscriber->package_id
                && $reason === ServiceExtensionReason::Payment
                && $source instanceof Payment && $source->id === $payment->id
        )->andReturn((new ServiceExtension)->forceFill(['id' => 7]));

        $stale = Payment::query()->find($payment->id);
        $this->service()->applyResult($payment, $this->confirmed($payment));
        $again = $this->service()->applyResult($stale, $this->confirmed($stale));

        $this->assertSame(PaymentStatus::Confirmed, $again->status);
        $this->assertNotNull($again->applied_at);
        $this->assertSame(1, LedgerEntry::query()->count());
        $this->assertSame(50000, LedgerEntry::query()->first()->amount_minor);
        Event::assertDispatchedTimes(PaymentConfirmed::class, 1);
        $this->assertTrue(AuditLog::query()->where('action', 'payment.confirmed')->exists());
    }

    public function test_a_failed_renewal_rolls_back_the_confirmation(): void
    {
        $payment = $this->service()->initiate($this->request($this->subscriber()));
        $this->subscriberService->shouldReceive('renew')->andThrow(new RuntimeException('down'));

        try {
            $this->service()->applyResult($payment, $this->confirmed($payment));
            $this->fail('Expected the renewal error.');
        } catch (RuntimeException) {
        }

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(0, LedgerEntry::query()->count());
    }

    public function test_results_with_another_amount_or_currency_are_rejected(): void
    {
        $payment = $this->service()->initiate($this->request($this->subscriber()));
        $this->subscriberService->shouldNotReceive('renew');

        foreach ([new Money(40000, 'UGX'), new Money(50000, 'KES'), null] as $amount) {
            try {
                $this->service()->applyResult($payment, new GatewayResult(PaymentStatus::Confirmed, $payment->provider_reference, amount: $amount));
                $this->fail('Expected the result to be rejected.');
            } catch (PaymentResultRejected) {
            }
        }

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(0, LedgerEntry::query()->count());
        $this->assertSame(3, $payment->events()->where('type', 'result_rejected')->count());
    }

    public function test_a_result_for_another_collection_is_rejected(): void
    {
        $payment = $this->service()->initiate($this->request($this->subscriber()));

        $this->expectException(PaymentResultRejected::class);
        $this->service()->applyResult($payment, new GatewayResult(PaymentStatus::Confirmed, 'other', amount: $payment->amount()));
    }

    public function test_simulator_confirms_most_numbers_and_fails_0000(): void
    {
        Event::fake([PaymentFailed::class]);

        $ok = $this->service()->refresh($this->service()->initiate($this->request($this->subscriber())));
        $this->assertSame(PaymentStatus::Confirmed, $ok->status);

        $bad = $this->service()->initiate($this->request($this->subscriber(), ['payerPhone' => '0700000000']));
        $this->assertSame('+256700000000', $bad->payer_phone);
        $bad = $this->service()->refresh($bad);

        $this->assertSame(PaymentStatus::Failed, $bad->status);
        $this->assertNotNull($bad->failure_reason);
        $this->assertSame(0, $bad->ledgerEntries()->count());
        Event::assertDispatchedTimes(PaymentFailed::class, 1);
    }

    public function test_simulator_is_refused_in_production(): void
    {
        $payment = $this->service()->initiate($this->request($this->subscriber()));
        $this->app['env'] = 'production';

        try {
            $this->service()->initiate($this->request($this->subscriber()));
            $this->fail('Expected the simulator to be refused.');
        } catch (PaymentException) {
        }

        $this->expectExceptionMessage('cannot be used in production');
        $this->service()->refresh($payment);
    }

    public function test_manual_payments_confirm_and_respect_the_renewal_switch(): void
    {
        $subscriber = $this->subscriber();
        $this->subscriberService->shouldReceive('renew')->once()->andReturn((new ServiceExtension)->forceFill(['id' => 1]));

        $renewing = $this->manual($subscriber);
        $this->assertSame(PaymentStatus::Confirmed, $renewing->status);
        $this->assertSame('RCT-000001', $renewing->receipt_number);
        $this->assertNotNull($renewing->applied_at);

        $plain = $this->manual($subscriber, ['method' => PaymentMethod::Bank, 'renewsService' => false, 'receiptNumber' => 'BNK-1']);
        $this->assertFalse($plain->renews_service);
        $this->assertNull($plain->applied_at);

        foreach ([PaymentPurpose::Installation, PaymentPurpose::Other] as $purpose) {
            $fee = $this->manual($subscriber, ['purpose' => $purpose, 'renewsService' => true]);
            $this->assertFalse($fee->renews_service);
            $this->assertNull($fee->applied_at);
        }

        $this->assertSame(4, LedgerEntry::query()->count());
    }

    public function test_manual_payments_are_not_recorded_twice(): void
    {
        $subscriber = $this->subscriber();
        $first = $this->manual($subscriber, ['receiptNumber' => 'R1', 'metadata' => ['idempotency_key' => 'k1']]);
        $repeat = $this->manual($subscriber, ['receiptNumber' => 'R1', 'metadata' => ['idempotency_key' => 'k1']]);

        $this->assertSame($first->id, $repeat->id);

        $this->expectException(ValidationException::class);
        $this->manual($subscriber, ['receiptNumber' => 'R1']);
    }

    public function test_payments_match_subscribers_by_account_number(): void
    {
        $subscriber = $this->subscriber(['account_number' => 'SUB-000042']);

        $payment = $this->manual(null, ['metadata' => ['payer_reference' => 'sub-000042']]);

        $this->assertSame($subscriber->id, $payment->subscriber_id);
        $this->assertSame($subscriber->package_id, $payment->package_id);
        $this->assertNotNull($payment->applied_at);
    }

    public function test_account_numbers_from_other_accounts_do_not_match(): void
    {
        $this->subscriber(['account_number' => 'SUB-9'], $this->makeAccount('Other'));

        $payment = $this->manual(null, ['metadata' => ['payer_reference' => 'SUB-9']]);

        $this->assertNull($payment->subscriber_id);
        $this->assertContains('renewal_skipped', $this->eventTypes($payment));
    }

    public function test_new_payments_need_a_sellable_package(): void
    {
        $subscriber = $this->subscriber();
        $archived = $this->package();
        $archived->delete();
        $off = $this->package(['status' => PackageStatus::Off]);
        $hidden = $this->package(['status' => PackageStatus::Hidden]);

        foreach ([[$archived, 'console'], [$off, 'console'], [$hidden, 'portal']] as [$package, $channel]) {
            try {
                $this->manual($subscriber, ['package' => $package, 'channel' => $channel]);
                $this->fail('Expected the package to be refused.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('package_id', $e->errors());
            }
        }

        $this->assertSame($hidden->id, $this->manual($subscriber, ['package' => $hidden])->package_id);
    }

    public function test_a_pending_payment_still_renews_a_package_archived_later(): void
    {
        $subscriber = $this->subscriber();
        $payment = $this->service()->initiate($this->request($subscriber));
        $subscriber->package->delete();

        $payment = $this->service()->applyResult($payment, $this->confirmed($payment));

        $this->assertNotNull($payment->applied_at);
        $this->assertTrue($payment->fresh()->package->trashed());
    }

    public function test_invoice_payments_use_invoicing_only_when_bound(): void
    {
        $subscriber = $this->subscriber();
        $invoice = Invoice::factory()->create(['subscriber_id' => $subscriber->id, 'renews_service' => true]);
        $this->subscriberService->shouldNotReceive('renew');
        $this->app->offsetUnset(InvoiceService::class);

        $deferred = $this->manual(null, ['invoice' => $invoice, 'purpose' => PaymentPurpose::Invoice]);
        $this->assertSame(PaymentStatus::Confirmed, $deferred->status);
        $this->assertNull($deferred->applied_at);
        $this->assertSame($subscriber->id, $deferred->subscriber_id);
        $this->assertContains('invoice_deferred', $this->eventTypes($deferred));

        $invoices = Mockery::mock(InvoiceService::class);
        $invoices->shouldReceive('applyPayment')->once()
            ->withArgs(fn ($i, $p) => $i->is($invoice) && $p->status === PaymentStatus::Confirmed)
            ->andReturn($invoice);
        $this->app->instance(InvoiceService::class, $invoices);

        $applied = $this->manual(null, ['invoice' => $invoice, 'purpose' => PaymentPurpose::Invoice]);
        $this->assertNotNull($applied->applied_at);
    }

    public function test_reversal_adds_an_opposite_ledger_entry(): void
    {
        Event::fake([PaymentReversed::class]);
        $payment = $this->manual($this->subscriber());

        $reversed = $this->service()->reverse($payment, 'Charged twice');

        $this->assertSame(PaymentStatus::Reversed, $reversed->status);
        $entries = $payment->ledgerEntries()->orderBy('id')->get();
        $this->assertCount(2, $entries);
        $this->assertSame(50000, $entries[0]->amount_minor);
        $this->assertSame(LedgerEntryType::Reversal, $entries[1]->type);
        $this->assertSame(-50000, $entries[1]->amount_minor);
        $this->assertSame($entries[0]->id, $entries[1]->reverses_entry_id);
        Event::assertDispatchedTimes(PaymentReversed::class, 1);

        $this->assertSame($entries[1]->id, app(Ledger::class)->reverse($entries[0], 'again')->id);

        $this->expectException(PaymentException::class);
        $this->service()->reverse($payment, 'again');
    }

    public function test_ledger_posts_a_payment_once(): void
    {
        $payment = $this->manual($this->subscriber());
        $ledger = app(Ledger::class);

        $this->assertSame($ledger->postPayment($payment)->id, $ledger->postPayment($payment)->id);
        $this->assertSame(1, LedgerEntry::query()->count());
    }

    public function test_records_from_other_accounts_are_refused(): void
    {
        $other = $this->makeAccount('Other');
        $foreign = $this->subscriber([], $other);
        $foreignPayment = $this->as($other, fn () => $this->manual($foreign));

        try {
            $this->manual($foreign);
            $this->fail('Expected a missing subscriber.');
        } catch (ModelNotFoundException) {
        }

        $this->expectException(ModelNotFoundException::class);
        $this->service()->reverse($foreignPayment, 'nope');
    }

    public function test_amounts_must_be_positive_and_in_the_account_currency(): void
    {
        foreach ([new Money(0, 'UGX'), new Money(100, 'USD')] as $amount) {
            try {
                $this->manual(null, ['amount' => $amount, 'purpose' => PaymentPurpose::Other]);
                $this->fail('Expected the amount to be refused.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('amount', $e->errors());
            }
        }
    }
}
