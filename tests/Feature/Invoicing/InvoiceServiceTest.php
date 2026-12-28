<?php

namespace Tests\Feature\Invoicing;

use App\Contracts\InvoiceService;
use App\Data\GatewayResult;
use App\Data\InvoiceLine;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ServiceExtensionReason;
use App\Events\InvoiceIssued;
use App\Events\PaymentReversed;
use App\Models\Invoice;
use App\Models\Package;
use App\Models\ServiceExtension;
use App\Services\Invoicing\InvoiceManager;
use App\Services\Invoicing\InvoicingSettings;
use App\Support\Money;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InvoiceServiceTest extends TestCase
{
    use CreatesInvoices, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoicing();
    }

    public function test_the_contract_is_bound(): void
    {
        $this->assertInstanceOf(InvoiceManager::class, app(InvoiceService::class));
    }

    public function test_create_numbers_and_taxes_an_itemized_invoice(): void
    {
        Event::fake([InvoiceIssued::class]);
        app(InvoicingSettings::class)->save(['prefix' => 'ACME-', 'tax_rate_bps' => 1800]);
        $subscriber = $this->subscriber();

        $invoice = $this->invoices()->create($subscriber, [$this->line(10000, 2, 'Cable'), $this->line(5000)], now()->addDays(3), 'Thanks');

        $this->assertSame('ACME-000001', $invoice->number);
        $this->assertSame(InvoiceStatus::Pending, $invoice->status);
        $this->assertSame(25000, $invoice->subtotal_minor);
        $this->assertSame(1800, $invoice->tax_rate_bps);
        $this->assertSame(4500, $invoice->tax_minor);
        $this->assertSame(29500, $invoice->total_minor);
        $this->assertFalse($invoice->renews_service);
        $this->assertSame([20000, 5000], $invoice->items()->orderBy('id')->pluck('total_minor')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(1, $this->audited('invoice.issued'));
        Event::assertDispatched(InvoiceIssued::class, fn ($event) => $event->invoice->is($invoice));

        app(InvoicingSettings::class)->save(['tax_rate_bps' => 0]);
        $this->assertSame(1800, $invoice->fresh()->tax_rate_bps);
        $this->assertSame('ACME-000002', $this->invoice($subscriber)->number);
    }

    public function test_numbering_skips_numbers_already_taken(): void
    {
        Invoice::factory()->create(['number' => 'INV-000001']);

        $this->assertSame('INV-000002', $this->invoice()->number);
    }

    public function test_create_refuses_invalid_lines(): void
    {
        $subscriber = $this->subscriber();

        foreach ([[], [$this->line(0)], [$this->line(-5)], [$this->line(100, 0)], [$this->line(100, 1, ' ')], [new InvoiceLine('X', new Money(100, 'USD'))]] as $lines) {
            try {
                $this->invoices()->create($subscriber, $lines, now()->addDay());
                $this->fail('Invalid lines were accepted.');
            } catch (ValidationException) {
                $this->assertSame(0, Invoice::query()->count());
            }
        }
    }

    public function test_services_refuse_records_of_another_account(): void
    {
        $other = $this->makeAccount('Other');
        $foreign = $this->subscriber([], $other);

        $this->expectException(ModelNotFoundException::class);
        $this->invoices()->create($foreign, [$this->line()], now()->addDay());
    }

    public function test_renewal_invoices_bill_the_package_once_while_open(): void
    {
        $this->travelTo(now()->startOfMinute());
        $subscriber = $this->subscriber(['expires_at' => now()->addDays(3), 'discount_type' => 'percent', 'discount_value' => 1000]);

        $invoice = $this->invoices()->createRenewal($subscriber);

        $this->assertTrue($invoice->renews_service);
        $this->assertSame($subscriber->package_id, $invoice->package_id);
        $this->assertSame(45000, $invoice->total_minor);
        $this->assertTrue($invoice->due_at->equalTo($subscriber->expires_at));
        $this->assertTrue($invoice->period_start->equalTo($subscriber->expires_at));
        $this->assertTrue($invoice->period_end->greaterThan($invoice->period_start));

        $this->assertTrue($this->invoices()->createRenewal($subscriber)->is($invoice));
        $this->assertSame(1, Invoice::query()->count());
    }

    public function test_renewal_invoices_need_a_sellable_priced_package(): void
    {
        $off = Package::factory()->off()->create();
        $free = Package::factory()->create(['price_minor' => 0]);
        $archived = Package::factory()->create();
        $archived->delete();

        foreach ([$off, $free, $archived] as $package) {
            try {
                $this->invoices()->createRenewal($this->subscriber(['package_id' => $package->id]));
                $this->fail('An unsellable package was invoiced.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('package_id', $e->errors());
            }
        }

        $hidden = Package::factory()->hidden()->create();
        $this->assertTrue($this->invoices()->createRenewal($this->subscriber(['package_id' => $hidden->id]))->exists);
    }

    public function test_partial_and_full_payments_settle_and_renew_once(): void
    {
        $this->travelTo(now()->startOfMinute());
        $subscriber = $this->subscriber(['expires_at' => now()->addDays(2)]);
        $invoice = $this->invoices()->createRenewal($subscriber);

        $this->pay($invoice, 20000);
        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Partial, $invoice->status);
        $this->assertSame(30000, $invoice->balance()->minor);
        $this->assertSame(0, ServiceExtension::query()->count());

        $payment = $this->pay($invoice, 30000);
        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);
        $this->assertNotNull($invoice->paid_at);
        $this->assertNotNull($payment->applied_at);

        $extension = ServiceExtension::query()->sole();
        $this->assertSame(ServiceExtensionReason::Payment, $extension->reason);
        $this->assertSame($payment->id, (int) $extension->source_id);
        $this->assertSame($payment->getMorphClass(), $extension->source_type);
        $this->assertTrue($subscriber->fresh()->expires_at->greaterThan(now()->addDays(20)));

        $this->invoices()->applyPayment($invoice, $payment);
        $this->assertSame(50000, $invoice->fresh()->paid_minor);
        $this->assertSame(1, ServiceExtension::query()->count());
    }

    public function test_payments_that_do_not_renew_leave_service_alone(): void
    {
        $invoice = $this->invoices()->createRenewal($this->subscriber());
        $this->pay($invoice, 50000, ['renewsService' => false]);

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(0, ServiceExtension::query()->count());

        $manual = $this->invoice();
        $this->pay($manual, 50000);
        $this->assertSame(InvoiceStatus::Paid, $manual->fresh()->status);
        $this->assertSame(0, ServiceExtension::query()->count());
    }

    public function test_a_deleted_subscriber_does_not_block_confirmation(): void
    {
        $subscriber = $this->subscriber();
        $invoice = $this->invoices()->createRenewal($subscriber);
        $subscriber->delete();

        $payment = $this->pay($invoice, 50000);

        $this->assertSame(PaymentStatus::Confirmed, $payment->status);
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(1, $this->audited('invoice.renewal_skipped'));
    }

    public function test_late_payments_are_recorded_and_audited(): void
    {
        config(['payments.simulator.auto_settle' => false]);

        foreach (['paid', 'cancelled'] as $state) {
            $invoice = $this->invoices()->createRenewal($this->subscriber());
            $late = $this->payments()->initiate($this->paymentRequest($invoice, 50000, ['method' => PaymentMethod::MobileMoney]));

            $state === 'paid' ? $this->pay($invoice, 50000) : $this->invoices()->cancel($invoice);
            $renewals = ServiceExtension::query()->count();

            $this->payments()->applyResult($late, new GatewayResult(PaymentStatus::Confirmed, amount: $late->amount()));

            $invoice->refresh();
            $this->assertSame($state, $invoice->status->value);
            $this->assertSame($state === 'paid' ? 100000 : 50000, $invoice->paid_minor);
            $this->assertSame($renewals, ServiceExtension::query()->count());
            $this->assertNotNull($late->fresh()->applied_at);
        }

        $this->assertSame(2, $this->audited('invoice.late_payment'));
    }

    public function test_overpayments_are_audited(): void
    {
        $invoice = $this->invoice();
        $this->pay($invoice, 60000);

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(10000, $invoice->fresh()->overpaid()->minor);
        $this->assertSame(1, $this->audited('invoice.overpaid'));
    }

    public function test_reversals_reopen_the_invoice_once(): void
    {
        $this->travelTo(now()->startOfMinute());
        $subscriber = $this->subscriber(['expires_at' => now()->addDays(2)]);
        $expiry = $subscriber->expires_at;
        $invoice = $this->invoices()->createRenewal($subscriber);
        $first = $this->pay($invoice, 20000);
        $second = $this->pay($invoice, 30000);

        $reversed = $this->payments()->reverse($second, 'Mistake');
        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Partial, $invoice->status);
        $this->assertSame(20000, $invoice->paid_minor);
        $this->assertNull($invoice->paid_at);
        $this->assertTrue($subscriber->fresh()->expires_at->equalTo($expiry));

        PaymentReversed::dispatch($reversed);
        $this->assertSame(20000, $invoice->fresh()->paid_minor);
        $this->assertSame(1, $this->audited('invoice.payment_reversed'));

        $this->travel(3)->days();
        $this->payments()->reverse($first, 'Mistake');
        $this->assertSame(InvoiceStatus::Overdue, $invoice->fresh()->status);

        $this->pay($invoice, 50000);
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertTrue($subscriber->fresh()->expires_at->greaterThan(now()->addDays(20)));
    }

    public function test_repaying_after_reversing_an_earlier_part_does_not_renew_twice(): void
    {
        $invoice = $this->invoices()->createRenewal($this->subscriber());
        $first = $this->pay($invoice, 20000);
        $this->pay($invoice, 30000);

        $this->payments()->reverse($first, 'Mistake');
        $this->pay($invoice, 20000);

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(1, ServiceExtension::query()->where('reason', 'payment')->count());
        $this->assertSame(1, $this->audited('invoice.renewal_skipped'));
    }

    public function test_only_unpaid_invoices_can_be_cancelled(): void
    {
        $invoice = $this->invoice();
        $this->invoices()->cancel($invoice);
        $this->assertSame(InvoiceStatus::Cancelled, $invoice->fresh()->status);
        $this->assertNotNull($invoice->fresh()->cancelled_at);
        $this->assertSame(1, $this->audited('invoice.cancelled'));

        $partial = $this->invoice();
        $this->pay($partial, 1000);

        $this->expectException(ValidationException::class);
        $this->invoices()->cancel($partial);
    }
}
