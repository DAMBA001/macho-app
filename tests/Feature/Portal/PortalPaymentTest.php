<?php

namespace Tests\Feature\Portal;

use App\Contracts\InvoiceService;
use App\Contracts\PaymentService;
use App\Data\GatewayResult;
use App\Data\InvoiceLine;
use App\Enums\AuditSource;
use App\Enums\InvoiceStatus;
use App\Enums\PackageStatus;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\VoucherStatus;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Services\Payments\GatewayException;
use App\Services\Payments\PaymentException;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class PortalPaymentTest extends TestCase
{
    use BuildsPortal, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    public function test_renewal_charges_the_server_price_and_polls_until_settled(): void
    {
        $this->as($this->account, fn () => $this->subscriber->forceFill(['discount_type' => 'percent', 'discount_value' => 1000])->save());
        $this->signIn();

        $this->get($this->url('renew'))->assertOk()->assertSee('UGX 45,000');

        $response = $this->post($this->url('renew.store'), ['payer_phone' => '0700 123 456', 'amount' => 1, 'amount_minor' => 1]);
        $payment = $this->payment();

        $response->assertRedirect($this->url('payments.show', ['payment' => $payment->id]));
        $this->assertSame(45000, $payment->amount_minor);
        $this->assertSame('portal', $payment->channel);
        $this->assertSame(PaymentPurpose::Renewal, $payment->purpose);
        $this->assertSame($this->subscriber->id, $payment->subscriber_id);
        $this->assertSame('+256700123456', $payment->payer_phone);
        $this->assertSame(AuditSource::Portal, $this->as($this->account, fn () => AuditLog::query()->where('action', 'portal.renewal.started')->sole())->source);

        $this->get($this->url('payments.show', ['payment' => $payment->id]))->assertOk()->assertSee('Confirm on your phone');
        $this->getJson($this->url('payments.status', ['payment' => $payment->id]))->assertExactJson(['status' => 'pending', 'settled' => false]);

        $expiry = $this->subscriber->expires_at;
        $this->as($this->account, fn () => app(PaymentService::class)->applyResult($payment, new GatewayResult(PaymentStatus::Confirmed, amount: $payment->amount())));

        $this->getJson($this->url('payments.status', ['payment' => $payment->id]))->assertExactJson(['status' => 'confirmed', 'settled' => true]);
        $this->get($this->url('payments.show', ['payment' => $payment->id]))->assertOk()->assertSee('Payment received');
        $this->assertTrue($this->as($this->account, fn () => $this->subscriber->fresh())->expires_at->greaterThan($expiry));
    }

    public function test_polling_checks_the_gateway_after_a_while(): void
    {
        $this->signIn();
        $this->post($this->url('renew.store'), ['payer_phone' => '0700123456']);
        $payment = $this->payment();

        $this->travel(15)->seconds();
        $this->getJson($this->url('payments.status', ['payment' => $payment->id]))->assertJson(['status' => 'confirmed']);
    }

    public function test_repeated_submissions_start_one_payment(): void
    {
        $this->signIn();
        $token = (string) Str::uuid();

        $this->post($this->url('renew.store'), ['payer_phone' => '0700123456', 'submission_token' => $token]);
        $this->post($this->url('renew.store'), ['payer_phone' => '0700123456', 'submission_token' => $token]);
        $this->post($this->url('renew.store'), ['payer_phone' => '0700123456', 'submission_token' => (string) Str::uuid()]);

        $this->assertSame(1, $this->as($this->account, fn () => Payment::query()->count()));
    }

    public function test_renewal_pays_an_open_renewal_invoice_instead(): void
    {
        $invoice = $this->as($this->account, fn () => app(InvoiceService::class)->createRenewal($this->subscriber));
        $this->as($this->account, fn () => $invoice->forceFill(['paid_minor' => 20000, 'status' => InvoiceStatus::Partial])->save());
        config(['payments.simulator.auto_settle' => true]);
        $this->signIn();

        $this->get($this->url('renew'))->assertOk()->assertSee($invoice->number)->assertSee('UGX 30,000');
        $this->post($this->url('renew.store'), ['payer_phone' => '0700123456'])->assertSessionHasNoErrors();

        $payment = $this->payment();
        $this->assertSame($invoice->id, $payment->invoice_id);
        $this->assertSame(30000, $payment->amount_minor);
        $this->assertSame(PaymentPurpose::Invoice, $payment->purpose);
        $this->assertSame('portal', $payment->channel);
        $this->assertSame(InvoiceStatus::Paid, $this->as($this->account, fn () => $invoice->fresh())->status);
    }

    public function test_renewal_is_not_offered_for_packages_that_cannot_be_sold_here(): void
    {
        $this->signIn();

        foreach ([PackageStatus::Hidden, PackageStatus::Off] as $status) {
            $this->as($this->account, fn () => $this->package->forceFill(['status' => $status])->save());
            $this->get($this->url('renew'))->assertOk()->assertSee('cannot be renewed online');
            $this->post($this->url('renew.store'), ['payer_phone' => '0700123456'])->assertSessionHasErrors('payment');
        }

        $this->as($this->account, function () {
            $this->package->forceFill(['status' => PackageStatus::Live])->save();
            $this->package->delete();
        });

        $this->get($this->url())->assertOk()->assertSee('Home 10')->assertDontSee('Renew for');
        $this->post($this->url('renew.store'), ['payer_phone' => '0700123456'])->assertSessionHasErrors('payment');
        $this->assertSame(0, $this->as($this->account, fn () => Payment::query()->count()));
    }

    public function test_renewal_respects_the_subscribers_router(): void
    {
        $router = $this->router();
        $this->as($this->account, fn () => $this->package->routers()->attach($router->id));
        $this->signIn();

        $this->get($this->url('renew'))->assertSee('cannot be renewed online');

        $this->as($this->account, fn () => $this->subscriber->forceFill(['mikrotik_device_id' => $router->id])->save());
        $this->post($this->url('renew.store'), ['payer_phone' => '0700123456'])->assertSessionHasNoErrors();
        $this->assertSame($router->id, $this->payment()->mikrotik_device_id);
    }

    public function test_payment_failures_are_readable(): void
    {
        config(['payments.simulator.auto_settle' => true]);
        $this->signIn();

        $this->post($this->url('renew.store'), ['payer_phone' => 'abc'])->assertSessionHasErrors('payer_phone');
        $this->post($this->url('renew.store'), ['payer_phone' => ['x']])->assertSessionHasErrors('payer_phone');

        $this->post($this->url('renew.store'), ['payer_phone' => '0700100000']);
        $failed = $this->payment();
        $this->get($this->url('payments.show', ['payment' => $failed->id]))->assertOk()->assertSee('Payment not completed');
    }

    public function test_gateway_errors_are_readable(): void
    {
        $mock = Mockery::mock(PaymentService::class);
        $mock->shouldReceive('initiate')->twice()->andThrowExceptions([new PaymentException('internal'), new GatewayException('internal')]);
        $this->app->instance(PaymentService::class, $mock);
        $this->signIn();

        foreach ([1, 2] as $attempt) {
            $this->post($this->url('renew.store'), ['payer_phone' => '0700123456'])
                ->assertSessionHasErrors(['payment' => 'Mobile money payments are unavailable right now. Please try again later.']);
        }
    }

    public function test_an_open_invoice_balance_can_be_paid(): void
    {
        $invoice = $this->as($this->account, fn () => app(InvoiceService::class)->create(
            $this->subscriber, [new InvoiceLine('Installation', new Money(25000, 'UGX'))], now()->addDays(3),
        ));
        config(['payments.simulator.auto_settle' => true]);
        $this->signIn();

        $this->get($this->url('invoices.show', ['invoice' => $invoice->id]))->assertOk()->assertSee('Installation')->assertSee('Pay UGX 25,000');
        $this->post($this->url('invoices.pay', ['invoice' => $invoice->id]), ['payer_phone' => '0700123456', 'amount' => 5])->assertSessionHasNoErrors();

        $payment = $this->payment();
        $this->assertSame(25000, $payment->amount_minor);
        $this->assertSame($invoice->id, $payment->invoice_id);
        $this->assertFalse($payment->renews_service);
        $this->assertSame(InvoiceStatus::Paid, $this->as($this->account, fn () => $invoice->fresh())->status);

        $this->post($this->url('invoices.pay', ['invoice' => $invoice->id]), ['payer_phone' => '0700123456'])->assertSessionHasErrors('payment');
    }

    public function test_vouchers_are_redeemed_onto_the_signed_in_subscriber(): void
    {
        $router = $this->router();
        $voucher = $this->as($this->account, function () use ($router) {
            $this->subscriber->forceFill(['mikrotik_device_id' => $router->id])->save();
            $batch = VoucherBatch::factory()->create(['package_id' => $this->package->id]);

            return Voucher::factory()->create(['voucher_batch_id' => $batch->id, 'code' => 'HOME1234']);
        });
        $expiry = $this->subscriber->expires_at;
        $this->signIn();

        $this->post($this->url('voucher'), ['code' => 'NOPE0000'])
            ->assertRedirect($this->url('renew'))
            ->assertSessionHasErrors(['code' => 'This voucher code is not valid.']);
        $this->followingRedirects()->post($this->url('voucher'), ['code' => 'NOPE0001'])->assertSee('This voucher code is not valid.');

        $this->post($this->url('voucher'), ['code' => 'home 1234'])->assertRedirect($this->url());

        $voucher = $this->as($this->account, fn () => $voucher->fresh());
        $this->assertSame(VoucherStatus::Redeemed, $voucher->status);
        $this->assertSame($this->subscriber->id, $voucher->subscriber_id);
        $this->assertTrue($this->as($this->account, fn () => $this->subscriber->fresh())->expires_at->greaterThan($expiry));
        $this->assertTrue($this->as($this->account, fn () => AuditLog::query()->where('action', 'portal.voucher.redeemed')->exists()));

        $this->post($this->url('voucher'), ['code' => 'HOME1234'])->assertSessionHasErrors(['code' => 'This voucher has already been used.']);
    }

    public function test_voucher_attempts_are_rate_limited(): void
    {
        config(['portal.limits.voucher.per_subscriber' => 2]);
        $this->signIn();

        $this->post($this->url('voucher'), ['code' => 'AAAA1111'])->assertRedirect();
        $this->post($this->url('voucher'), ['code' => 'BBBB2222'])->assertRedirect();
        $this->post($this->url('voucher'), ['code' => 'CCCC3333'])->assertStatus(429);
    }

    public function test_another_workspaces_voucher_cannot_be_used(): void
    {
        $rival = $this->workspace('Rival');
        $this->as($rival, function () {
            $batch = VoucherBatch::factory()->create(['package_id' => Package::factory()->create()->id]);
            Voucher::factory()->create(['voucher_batch_id' => $batch->id, 'code' => 'RIVAL123']);
        });
        $this->signIn();

        $this->post($this->url('voucher'), ['code' => 'RIVAL123'])->assertSessionHasErrors('code');
    }

    public function test_another_subscribers_payments_and_invoices_are_not_found(): void
    {
        $other = $this->customer();
        $rival = $this->workspace('Rival');
        $foreign = $this->customer($rival);
        $this->signIn();

        foreach ([[$this->account, $other], [$rival, $foreign]] as [$account, $owner]) {
            [$invoice, $payment] = $this->as($account, fn () => [
                Invoice::factory()->create(['subscriber_id' => $owner->id]),
                Payment::factory()->confirmed()->create(['subscriber_id' => $owner->id]),
            ]);

            $this->get($this->url('invoices.show', ['invoice' => $invoice->id]))->assertNotFound();
            $this->get($this->url('invoices.pdf', ['invoice' => $invoice->id]))->assertNotFound();
            $this->post($this->url('invoices.pay', ['invoice' => $invoice->id]), ['payer_phone' => '0700123456'])->assertNotFound();
            $this->get($this->url('receipts.show', ['payment' => $payment->id]))->assertNotFound();
            $this->get($this->url('receipts.pdf', ['payment' => $payment->id]))->assertNotFound();
            $this->get($this->url('payments.show', ['payment' => $payment->id]))->assertNotFound();
            $this->getJson($this->url('payments.status', ['payment' => $payment->id]))->assertNotFound();
            $this->get($this->url('billing'))->assertOk()->assertDontSee($invoice->number);
        }
    }

    private function payment(): Payment
    {
        return $this->as($this->account, fn () => Payment::query()->sole());
    }
}
