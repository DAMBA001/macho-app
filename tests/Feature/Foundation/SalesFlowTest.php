<?php

namespace Tests\Feature\Foundation;

use App\Contracts\AccessAuthorizer;
use App\Data\AccessRequest;
use App\Enums\InvoiceStatus;
use App\Enums\MessageStatus;
use App\Enums\VoucherStatus;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\Voucher;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Hotspot\BuildsHotspot;
use Tests\TestCase;

class SalesFlowTest extends TestCase
{
    use BuildsHotspot, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHotspot();
    }

    public function test_a_captive_portal_purchase_gets_the_customer_online(): void
    {
        config(['payments.simulator.auto_settle' => true]);
        [$account, $router] = $this->hotspotAccount();
        $package = $this->package($account);

        $this->get($this->portal($account, $router, 'show', $this->arrival()))->assertOk()->assertSee($package->name);
        $page = $this->post($this->portal($account, $router, 'purchase'), ['package_id' => $package->id, 'phone' => '0700123456'])
            ->assertSessionHasNoErrors()->headers->get('Location');

        $subscriber = $this->as($account, fn () => Subscriber::query()->sole());
        $this->get($page)->assertOk()->assertSee($subscriber->username)->assertSee('action="http://10.10.2.1/login"', false);
        $this->assertTrue($this->as($account, fn () => app(AccessAuthorizer::class)
            ->authorize(new AccessRequest($router, $subscriber->username, $subscriber->access_password, 'AA:BB:CC:DD:EE:FF', 'hotspot')))->accepted);
    }

    public function test_a_voucher_logs_in_on_the_captive_portal_once(): void
    {
        [$account, $router] = $this->hotspotAccount(attributes: ['settings' => ['hotspot' => ['username_prefix' => 'wifi-']]]);
        $package = $this->package($account);

        $this->actingAs($this->member($account))->post(route('vouchers.store'), [
            'package_id' => $package->id,
            'name' => 'Stall',
            'quantity' => 2,
            'code_type' => 'alphanumeric',
            'length' => 8,
        ])->assertSessionHasNoErrors();
        $voucher = $this->as($account, fn () => Voucher::query()->orderBy('id')->firstOrFail());
        $this->newBrowser();

        $this->get($this->portal($account, $router, 'show', $this->arrival()))->assertOk()->assertSee('data-panel="voucher"', false);
        $page = $this->post($this->portal($account, $router, 'voucher'), ['code' => strtolower($voucher->code)])
            ->assertSessionHasNoErrors()->headers->get('Location');

        $voucher = $this->as($account, fn () => $voucher->fresh());
        $subscriber = $this->as($account, fn () => Subscriber::query()->sole());
        $this->assertSame(VoucherStatus::Redeemed, $voucher->status);
        $this->assertSame('AA:BB:CC:DD:EE:FF', $voucher->redeemed_mac);
        $this->assertSame($router->id, $subscriber->mikrotik_device_id);
        $this->assertStringStartsWith('wifi-', $subscriber->username);

        $this->get($page)->assertOk()
            ->assertSee('Voucher accepted')
            ->assertSee($subscriber->username)
            ->assertSee($subscriber->access_password)
            ->assertSee('action="http://10.10.2.1/login"', false);
        $this->assertTrue($this->as($account, fn () => app(AccessAuthorizer::class)
            ->authorize(new AccessRequest($router, $subscriber->username, $subscriber->access_password, 'AA:BB:CC:DD:EE:FF', 'hotspot')))->accepted);

        $this->newBrowser();
        $this->get($page)->assertNotFound();
        $this->post($this->portal($account, $router, 'voucher'), ['code' => $voucher->code])
            ->assertSessionHasErrors(['code' => 'This voucher has already been used.']);
        $this->assertSame(1, $this->as($account, fn () => Subscriber::query()->count()));

        $this->post($this->portal($account, $router, 'login'), ['username' => $subscriber->username, 'password' => $subscriber->access_password])
            ->assertSessionHasNoErrors();
    }

    public function test_an_invoice_sends_an_sms_and_can_be_paid_in_parts(): void
    {
        [$account] = $this->hotspotAccount();
        $owner = $this->member($account);
        $subscriber = $this->as($account, fn () => Subscriber::factory()->create(['phone' => '+256700123456', 'expires_at' => now()->addDays(2)]));

        $schedule = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'invoicing:generate-renewals');
        $schedule->run($this->app);
        $schedule->run($this->app);

        $invoice = $this->as($account, fn () => Invoice::query()->sole());
        $message = $this->as($account, fn () => Message::query()->where('event', 'invoice_issued')->sole());
        $this->assertSame($subscriber->id, $message->subscriber_id);
        $this->assertSame(MessageStatus::Delivered, $message->status);
        $this->assertStringContainsString($invoice->number, $message->body);
        $this->assertStringContainsString($invoice->total()->format(), $message->body);
        $this->assertStringNotContainsString('{{', $message->body);

        $this->actingAs($owner)->get(route('messages.show', $message))->assertOk()->assertSee($invoice->number);
        $this->get(route('invoices.index', ['subscriber_id' => $subscriber->id]))->assertOk()->assertSee($invoice->number);

        $this->post(route('invoices.payments.store', $invoice), ['method' => 'cash', 'amount' => '20000'])->assertSessionHas('success');
        $this->assertSame(InvoiceStatus::Partial, $invoice->fresh()->status);

        $this->post(route('invoices.payments.store', $invoice), ['method' => 'mobile_money', 'amount' => '30000', 'payer_phone' => '+256700123456'])
            ->assertSessionHasNoErrors();
        $payment = Payment::query()->latest('id')->firstOrFail();
        $this->post(route('invoices.payments.refresh', [$invoice, $payment]))->assertSessionHasNoErrors();

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertTrue($subscriber->fresh()->expires_at->greaterThan(now()->addDays(20)));
        $this->get(route('payments.show', $payment))->assertOk()
            ->assertSee(route('invoices.show', $invoice))
            ->assertSee(route('receipts.show', $payment));
    }
}
