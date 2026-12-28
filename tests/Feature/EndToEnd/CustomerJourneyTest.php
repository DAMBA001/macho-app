<?php

namespace Tests\Feature\EndToEnd;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\SubscriberType;
use App\Enums\VoucherStatus;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\NetworkSession;
use App\Models\Package;
use App\Models\Payment;
use App\Models\ServiceExtension;
use App\Models\Subscriber;
use App\Models\Ticket;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CustomerJourneyTest extends TestCase
{
    use DrivesOperator, RefreshDatabase;

    private const MAC = 'AA:BB:CC:DD:EE:FF';

    protected bool $subscribeNewAccounts = false;

    private Package $wifi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOperator();

        $this->registerOperator();
        $this->package = $this->createPackage(['duration_unit' => 'month']);
        $this->wifi = $this->createPackage(['name' => 'Daily Wi-Fi', 'type' => 'hotspot', 'price' => '1500']);
        $this->connectRouter(['pppoe', 'hotspot']);
    }

    public function test_a_customer_buys_access_on_the_captive_portal(): void
    {
        $this->leaveConsole();
        $this->get($this->captive('show', $this->arrival()))->assertOk()
            ->assertSee('Daily Wi-Fi')
            ->assertDontSee('Home Fibre');

        $page = $this->post($this->captive('purchase'), ['package_id' => $this->wifi->id, 'phone' => '0700555111'])
            ->assertSessionHasNoErrors()->headers->get('Location');

        $payment = $this->as($this->account, fn () => Payment::query()->sole());
        $customer = $this->as($this->account, fn () => Subscriber::query()->sole());
        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertSame(1500, $payment->amount_minor);
        $this->assertSame(SubscriberType::Hotspot, $customer->type);

        $this->get($page)->assertOk()->assertSee('Waiting for your payment')->assertDontSee($customer->access_password);
        $this->getJson($page.'/status')->assertOk()->assertJsonPath('status', 'pending');
        $this->hotspotLogin($customer)->assertUnauthorized();

        $this->simulatorCallback($payment)()->assertSuccessful();

        $this->getJson($page.'/status')->assertOk()->assertJsonPath('status', 'confirmed');
        $this->get($page)->assertOk()
            ->assertSee($customer->username)
            ->assertSee($customer->access_password)
            ->assertSee('action="http://10.10.2.1/login"', false);

        $this->hotspotLogin($customer)->assertOk();
        $this->accounting($customer, 'Start', extra: ['Service-Type' => 'Login-User', 'Calling-Station-Id' => self::MAC])->assertNoContent();

        $this->returnToConsole();
        $session = $this->as($this->account, fn () => NetworkSession::query()->online()->sole());
        $this->get(route('sessions.index'))->assertOk()->assertSee(route('sessions.disconnect', $session->id), false);
        $this->getJson(route('analytics.dashboard'))->assertOk()->assertJsonPath('figures.revenue_today.value', 1500);
    }

    public function test_a_voucher_logs_a_customer_in_once(): void
    {
        $this->get(route('vouchers.create'))->assertOk();
        $this->post(route('vouchers.store'), [
            'package_id' => $this->wifi->id,
            'name' => 'Market stall',
            'quantity' => 1,
            'code_type' => 'alphanumeric',
            'length' => 8,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $voucher = $this->as($this->account, fn () => Voucher::query()->sole());
        $this->get(route('vouchers.batches.print', $voucher->voucher_batch_id))->assertOk()->assertSee($voucher->code);

        $this->leaveConsole();
        $this->get($this->captive('show', $this->arrival()))->assertOk()->assertSee('data-panel="voucher"', false);
        $page = $this->post($this->captive('voucher'), ['code' => $voucher->code])
            ->assertSessionHasNoErrors()->headers->get('Location');

        $customer = $this->as($this->account, fn () => Subscriber::query()->sole());
        $this->assertSame(VoucherStatus::Redeemed, $this->as($this->account, fn () => $voucher->fresh()->status));
        $this->get($page)->assertOk()
            ->assertSee('Voucher accepted')
            ->assertSee($customer->username)
            ->assertSee($customer->access_password);
        $this->hotspotLogin($customer)->assertOk();

        $this->leaveConsole();
        $this->get($this->captive('show', ['mac' => 'aa:bb:cc:dd:ee:00'] + $this->arrival()))->assertOk();
        $this->post($this->captive('voucher'), ['code' => $voucher->code])
            ->assertSessionHasErrors(['code' => 'This voucher has already been used.']);
        $this->assertSame(1, $this->as($this->account, fn () => Subscriber::query()->count()));

        $this->post($this->captive('login'), ['username' => $customer->username, 'password' => $customer->access_password])
            ->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_an_invoice_is_paid_in_part_and_then_in_full(): void
    {
        $this->subscriber = $this->createSubscriber();

        $this->get(route('invoices.create', ['subscriber_id' => $this->subscriber->id]))->assertOk();
        $this->post(route('invoices.renewal'), ['renewal_account_number' => $this->subscriber->account_number])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $invoice = $this->as($this->account, fn () => Invoice::query()->sole());
        $this->assertSame(InvoiceStatus::Pending, $invoice->status);
        $this->assertSame(50000, $invoice->total_minor);

        $this->post(route('invoices.payments.store', $invoice), ['method' => 'cash', 'amount' => '20000'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $invoice = $this->as($this->account, fn () => $invoice->fresh());
        $this->assertSame(InvoiceStatus::Partial, $invoice->status);
        $this->assertSame(20000, $invoice->paid_minor);
        $this->authorize($this->subscriber)->assertUnauthorized();

        $this->leaveConsole();
        $this->signIn();
        $this->get($this->url('invoices.show', ['invoice' => $invoice->id]))->assertOk()
            ->assertSee($invoice->number)
            ->assertSee('UGX 30,000');

        $this->returnToConsole();
        $this->post(route('invoices.payments.store', $invoice), [
            'method' => 'mobile_money', 'amount' => '30000', 'payer_phone' => $this->subscriber->phone,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $payment = $this->as($this->account, fn () => Payment::query()->latest('id')->firstOrFail());
        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertSame(InvoiceStatus::Partial, $this->as($this->account, fn () => $invoice->fresh()->status));

        $deliver = $this->simulatorCallback($payment);
        $deliver()->assertSuccessful();
        $deliver()->assertSuccessful();

        $this->as($this->account, function () use ($invoice) {
            $paid = $invoice->fresh();
            $this->assertSame(InvoiceStatus::Paid, $paid->status);
            $this->assertSame(50000, $paid->paid_minor);
            $this->assertSame(2, LedgerEntry::query()->count());
            $this->assertSame(50000, (int) LedgerEntry::query()->sum('amount_minor'));
            $this->assertSame(1, ServiceExtension::query()->count());
        });

        $this->authorize($this->subscriber)->assertOk();
        $this->get(route('invoices.show', $invoice))->assertOk()->assertSee($invoice->number);
        $this->get(route('receipts.show', $payment))->assertOk();
    }

    public function test_a_customer_renews_and_opens_a_ticket_on_the_customer_portal(): void
    {
        $this->subscriber = $this->createSubscriber();
        $this->authorize($this->subscriber)->assertUnauthorized();

        $this->leaveConsole();
        $this->get($this->url())->assertRedirect($this->url('login'));
        $this->get($this->url('login'))->assertOk();
        $this->signIn();
        $this->get($this->url())->assertOk()->assertSee('Alice Nakato');

        $this->get($this->url('renew'))->assertOk()->assertSee('UGX 50,000');
        $response = $this->post($this->url('renew.store'), ['payer_phone' => '0700123456'])->assertSessionHasNoErrors();
        $payment = $this->as($this->account, fn () => Payment::query()->sole());
        $response->assertRedirect($this->url('payments.show', ['payment' => $payment->id]));
        $this->assertSame('portal', $payment->channel);

        $this->getJson($this->url('payments.status', ['payment' => $payment->id]))->assertOk()->assertJsonPath('status', 'pending');
        $this->simulatorCallback($payment)()->assertSuccessful();
        $this->getJson($this->url('payments.status', ['payment' => $payment->id]))->assertOk()->assertJsonPath('status', 'confirmed');
        $this->get($this->url('payments.show', ['payment' => $payment->id]))->assertOk()->assertSee('Payment received');
        $this->get($this->url('receipts.show', ['payment' => $payment->id]))->assertOk();
        $this->authorize($this->subscriber)->assertOk();

        $this->get($this->url('tickets.create'))->assertOk();
        $this->post($this->url('tickets.store'), [
            'subject' => 'Slow internet', 'description' => 'Slow every evening', 'category' => 'speed',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $ticket = $this->as($this->account, fn () => Ticket::query()->sole());
        $this->assertSame('portal', $ticket->source);
        $this->assertSame($this->subscriber->id, $ticket->subscriber_id);

        $this->returnToConsole();
        $this->get(route('tickets.index'))->assertOk()->assertSee('Slow internet');
        $this->post(route('tickets.comments.store', $ticket), ['body' => 'We are checking the line', 'visibility' => 'public'])
            ->assertSessionHas('success');

        $this->leaveConsole();
        $this->signIn();
        $this->get($this->url('tickets.show', ['ticket' => $ticket->id]))->assertOk()->assertSee('We are checking the line');
        $this->post($this->url('tickets.reply', ['ticket' => $ticket->id]), ['body' => 'Thank you'])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->as($this->account, fn () => $ticket->comments()->count()));

        $this->post($this->url('logout'))->assertRedirect();
        $this->get($this->url())->assertRedirect($this->url('login'));
    }

    private function captive(string $name = 'show', array $parameters = []): string
    {
        return route('captive.'.$name, ['slug' => $this->account->slug, 'router' => $this->device->id] + $parameters);
    }

    private function arrival(): array
    {
        return ['mac' => strtolower(self::MAC), 'ip' => '10.10.2.20', 'link-login-only' => 'http://10.10.2.1/login'];
    }

    private function hotspotLogin(Subscriber $customer): TestResponse
    {
        return $this->authorize($customer, 'Login-User', ['Calling-Station-Id' => self::MAC]);
    }
}
