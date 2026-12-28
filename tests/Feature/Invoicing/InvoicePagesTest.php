<?php

namespace Tests\Feature\Invoicing;

use App\Contracts\PaymentService;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Services\Invoicing\BillingDocuments;
use App\Services\Invoicing\InvoicingSettings;
use App\Services\Payments\GatewayException;
use App\Services\Payments\PaymentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class InvoicePagesTest extends TestCase
{
    use CreatesInvoices, RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoicing();
        $this->owner = $this->member();
    }

    private function draft(string $number, array $overrides = []): array
    {
        return $overrides + [
            'account_number' => $number,
            'due_date' => now('Africa/Kampala')->addDays(5)->toDateString(),
            'notes' => "Line one\nLine two",
            'lines' => [
                ['description' => 'Router', 'quantity' => '2', 'unit_price' => '10,000'],
                ['description' => 'Installation', 'quantity' => '1', 'unit_price' => '5000'],
            ],
        ];
    }

    public function test_every_route_has_a_permission(): void
    {
        $routes = collect(Route::getRoutes())->filter(fn ($route) => Str::startsWith((string) $route->getName(), ['invoices.', 'receipts.']));
        $this->assertCount(16, $routes);

        foreach ($routes as $route) {
            $this->assertTrue(collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'can:')), $route->getName());
        }

        $this->assertSame(['payment'], Route::getRoutes()->getByName('receipts.show')->parameterNames());
    }

    public function test_list_filters_invoices(): void
    {
        $grace = $this->subscriber(['name' => 'Grace Achieng']);
        $first = $this->invoice($grace, 20000);
        $second = $this->invoice($this->subscriber(['name' => 'Peter Okello']), 30000);
        $this->pay($second, 30000);

        $this->actingAs($this->owner)->get(route('invoices.index'))
            ->assertOk()->assertSee($first->number)->assertSee($second->number)->assertSee('macho-table-stacked', false);

        $this->get(route('invoices.index', ['subscriber_id' => $grace->id]))->assertOk()->assertSee($first->number)->assertDontSee($second->number);
        $this->get(route('invoices.index', ['status' => 'paid']))->assertOk()->assertSee($second->number)->assertDontSee($first->number);
        $this->get(route('invoices.index', ['status' => 'open']))->assertOk()->assertSee($first->number)->assertDontSee($second->number);
        $this->get(route('invoices.index', ['q' => 'achieng']))->assertOk()->assertSee($first->number)->assertDontSee($second->number);
        $this->get(route('invoices.index', ['kind' => 'renewal']))->assertOk()->assertSee('No matching invoices');
        $this->get(route('invoices.index', ['from' => '2001-01-01', 'to' => '2001-01-02']))->assertOk()->assertSee('No matching invoices');
    }

    public function test_revenue_totals_need_revenue_view(): void
    {
        $this->invoice(null, 20000);
        $this->invoice(null, 30000);

        $this->actingAs($this->owner)->get(route('invoices.index'))->assertOk()->assertSee('UGX 50,000');
        $this->actingAs($this->member('support'))->get(route('invoices.index'))->assertOk()->assertDontSee('UGX 50,000')->assertSee('UGX 20,000');
    }

    public function test_an_invoice_is_previewed_before_it_is_issued(): void
    {
        app(InvoicingSettings::class)->save(['tax_rate_bps' => 1800]);
        $subscriber = $this->subscriber(['name' => 'Grace Achieng']);
        $draft = $this->draft($subscriber->account_number);

        $this->actingAs($this->owner)->get(route('invoices.create', ['subscriber_id' => $subscriber->id]))
            ->assertOk()->assertSee($subscriber->account_number);

        $preview = $this->post(route('invoices.preview'), $draft)
            ->assertOk()->assertSee('UGX 25,000')->assertSee('UGX 4,500')->assertSee('UGX 29,500');
        $this->assertSame(0, Invoice::query()->count());

        $this->post(route('invoices.draft'), $draft)->assertRedirect(route('invoices.create'))->assertSessionHasInput('account_number', $subscriber->account_number);
        $this->get(route('invoices.create'))->assertOk()->assertSee('Installation');

        $issue = $draft + ['submission_token' => $preview->viewData('submissionToken'), 'tax_rate_bps' => 1800];
        $this->post(route('invoices.store'), $issue)->assertSessionHasNoErrors();
        $this->post(route('invoices.store'), $issue)->assertSessionHasNoErrors();

        $invoice = Invoice::query()->sole();
        $this->assertSame(29500, $invoice->total_minor);
        $this->assertSame(2, $invoice->items()->count());
        $this->assertSame($draft['due_date'], $invoice->due_at->setTimezone('Africa/Kampala')->toDateString());

        $this->get(route('invoices.show', $invoice))->assertOk()->assertSee('Grace Achieng')->assertSee('Tax (18%)');
    }

    public function test_invalid_drafts_are_refused(): void
    {
        $subscriber = $this->subscriber();
        $this->actingAs($this->owner);

        $this->post(route('invoices.preview'), $this->draft('NOPE'))->assertSessionHasErrors('account_number');
        $this->post(route('invoices.preview'), $this->draft($subscriber->account_number, ['due_date' => '2001-01-01']))->assertSessionHasErrors('due_date');
        $this->post(route('invoices.preview'), $this->draft($subscriber->account_number, ['lines' => [['description' => 'X', 'quantity' => 1, 'unit_price' => 'abc']]]))
            ->assertSessionHasErrors('lines.0.unit_price');

        $this->post(route('invoices.store'), $this->draft($subscriber->account_number, ['submission_token' => (string) Str::uuid(), 'tax_rate_bps' => 500]))
            ->assertRedirect(route('invoices.create'))->assertSessionHasErrors('lines');
        $this->assertSame(0, Invoice::query()->count());
    }

    public function test_staff_can_issue_a_renewal_invoice(): void
    {
        $subscriber = $this->subscriber();

        $this->actingAs($this->owner)->post(route('invoices.renewal'), ['renewal_account_number' => $subscriber->account_number])->assertSessionHasNoErrors();
        $invoice = Invoice::query()->sole();
        $this->assertTrue($invoice->renews_service);

        $this->post(route('invoices.renewal'), ['renewal_account_number' => $subscriber->account_number])
            ->assertRedirect(route('invoices.show', $invoice))->assertSessionHas('success');
        $this->assertSame(1, Invoice::query()->count());

        $subscriber->package->delete();
        $this->invoices()->cancel($invoice);
        $this->post(route('invoices.renewal'), ['renewal_account_number' => $subscriber->account_number])->assertSessionHasErrors('renewal_account_number');
    }

    public function test_documents_use_branding_and_escape_terms(): void
    {
        $this->account->update(['brand_name' => 'Fast Net', 'brand_color' => '#123456', 'terms' => '<script>alert(1)</script>']);
        $invoice = $this->invoice();

        $this->actingAs($this->owner)->get(route('invoices.show', $invoice))
            ->assertOk()
            ->assertSee('Fast Net')
            ->assertSee('border-top-color: #123456', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_pdfs_embed_the_logo_and_disable_remote_resources(): void
    {
        Storage::fake('public');
        $image = imagecreatetruecolor(600, 300);
        ob_start();
        imagepng($image);
        Storage::disk('public')->put('logos/acme.png', ob_get_clean());
        $this->account->update(['logo_path' => 'logos/acme.png']);
        $invoice = $this->invoice();

        $documents = app(BillingDocuments::class);
        $options = $documents->options();
        $this->assertFalse($options->getIsRemoteEnabled());
        $this->assertFalse($options->getIsPhpEnabled());
        $this->assertSame(['data://'], array_keys($options->getAllowedProtocols()));
        $this->assertStringStartsWith('data:image/png;base64,', $documents->logoData($this->account));

        $response = $this->actingAs($this->owner)->get(route('invoices.pdf', $invoice))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString('/Image', $response->getContent());
    }

    public function test_manual_payments_are_capped_at_the_balance(): void
    {
        $invoice = $this->invoice();
        $this->actingAs($this->owner);

        $this->post(route('invoices.payments.store', $invoice), ['method' => 'cash', 'amount' => '50001'])->assertSessionHasErrors('amount');
        $this->post(route('invoices.payments.store', $invoice), ['method' => 'cash', 'amount' => '0'])->assertSessionHasErrors('amount');
        $this->post(route('invoices.payments.store', $invoice), ['method' => 'card', 'amount' => '100'])->assertSessionHasErrors('method');

        $token = (string) Str::uuid();
        $this->post(route('invoices.payments.store', $invoice), ['method' => 'cash', 'amount' => '20,000', 'submission_token' => $token])->assertSessionHas('success');
        $this->post(route('invoices.payments.store', $invoice), ['method' => 'cash', 'amount' => '20,000', 'submission_token' => $token])->assertSessionHas('success');

        $payment = Payment::query()->sole();
        $this->assertSame($invoice->id, $payment->invoice_id);
        $this->assertSame(PaymentPurpose::Invoice, $payment->purpose);
        $this->assertSame(InvoiceStatus::Partial, $invoice->fresh()->status);

        $this->post(route('invoices.payments.store', $invoice), ['method' => 'bank', 'amount' => '30001'])->assertSessionHasErrors('amount');
        $this->post(route('invoices.payments.store', $invoice), ['method' => 'bank', 'amount' => '30000', 'receipt_number' => 'BANK-1'])->assertSessionHas('success');
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(PaymentMethod::Bank, Payment::query()->where('receipt_number', 'BANK-1')->sole()->method);

        $this->post(route('invoices.payments.store', $invoice), ['method' => 'cash', 'amount' => '1'])->assertSessionHasErrors('amount');
    }

    public function test_mobile_money_prompts_pay_invoices(): void
    {
        $invoice = $this->invoice();
        $this->actingAs($this->owner);

        $this->post(route('invoices.payments.store', $invoice), ['method' => 'mobile_money', 'amount' => '1000', 'payer_phone' => 'abc'])
            ->assertSessionHasErrors('payer_phone');

        $this->post(route('invoices.payments.store', $invoice), ['method' => 'mobile_money', 'amount' => '10000', 'payer_phone' => '+256700120000'])
            ->assertSessionHas('error');
        $this->assertSame(InvoiceStatus::Pending, $invoice->fresh()->status);

        $this->post(route('invoices.payments.store', $invoice), ['method' => 'mobile_money', 'amount' => '10000', 'payer_phone' => '+256700123456'])
            ->assertSessionHas('success');
        $this->assertSame(InvoiceStatus::Partial, $invoice->fresh()->status);

        config(['payments.simulator.auto_settle' => false]);
        $this->post(route('invoices.payments.store', $invoice), ['method' => 'mobile_money', 'amount' => '10000', 'payer_phone' => '+256700123456'])
            ->assertSessionHas('success', 'Payment prompt sent. Waiting for the payer to approve it.');
        $pending = Payment::query()->where('status', PaymentStatus::Pending->value)->sole();
        $this->assertSame($invoice->id, $pending->invoice_id);

        $this->get(route('invoices.show', $invoice))->assertOk()->assertSee('Check status');
        $this->post(route('invoices.payments.refresh', [$invoice, $pending]))->assertRedirect(route('invoices.show', $invoice));
        $this->post(route('invoices.payments.refresh', [$this->invoice(), $pending]))->assertNotFound();
    }

    public function test_payment_failures_show_a_readable_message(): void
    {
        $invoice = $this->invoice();
        $this->actingAs($this->owner);

        $mock = $this->mock(PaymentService::class);
        $mock->shouldReceive('initiate')->andThrow(new GatewayException('Gateway is down.'));
        $mock->shouldReceive('recordManual')->andThrow(new PaymentException('Cannot record this.'));

        $this->post(route('invoices.payments.store', $invoice), ['method' => 'mobile_money', 'amount' => '1000', 'payer_phone' => '+256700123456'])
            ->assertSessionHasErrors(['method' => 'Gateway is down.']);
        $this->post(route('invoices.payments.store', $invoice), ['method' => 'cash', 'amount' => '1000'])
            ->assertSessionHasErrors(['method' => 'Cannot record this.']);
    }

    public function test_cancelling_needs_reconfirmation(): void
    {
        $invoice = $this->invoice();

        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->post(route('invoices.cancel', $invoice))->assertRedirect(route('password.confirm'));
        $this->assertSame(InvoiceStatus::Pending, $invoice->fresh()->status);

        $this->actingAs($this->owner)->post(route('invoices.cancel', $invoice))->assertSessionHas('success');
        $this->assertSame(InvoiceStatus::Cancelled, $invoice->fresh()->status);
        $this->post(route('invoices.cancel', $invoice))->assertSessionHas('error');
    }

    public function test_settings_are_merged_into_the_workspace(): void
    {
        $this->account->update(['settings' => ['other' => ['keep' => true]]]);
        $form = ['prefix' => 'NET/', 'tax_rate' => '12.5', 'due_days' => '10', 'recurring_enabled' => '0', 'recurring_lead_days' => '4'];

        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->get(route('invoices.settings.edit'))->assertRedirect(route('password.confirm'));
        $this->actingAs($this->owner)->get(route('invoices.settings.edit'))->assertOk();
        $this->put(route('invoices.settings.update'), ['tax_rate' => '101'] + $form)->assertSessionHasErrors('tax_rate');
        $this->put(route('invoices.settings.update'), ['prefix' => 'bad prefix'] + $form)->assertSessionHasErrors('prefix');
        $this->put(route('invoices.settings.update'), $form)->assertSessionHasNoErrors();

        $account = $this->account->fresh();
        $this->assertTrue($account->setting('other.keep'));
        $this->assertSame('NET/', $account->setting('invoicing.prefix'));
        $this->assertSame(1250, $account->setting('invoicing.tax_rate_bps'));
        $this->assertFalse($account->setting('invoicing.recurring_enabled'));
        $this->assertSame(1, $this->audited('invoicing_settings.updated'));
    }

    public function test_permissions_are_enforced(): void
    {
        $invoice = $this->invoice();
        $subscriber = $invoice->subscriber;

        $this->actingAs($this->member('viewer'))->get(route('invoices.index'))->assertForbidden();
        $this->get(route('invoices.show', $invoice))->assertForbidden();
        $this->get(route('invoices.pdf', $invoice))->assertForbidden();

        $this->actingAs($this->member('support'))->get(route('invoices.show', $invoice))
            ->assertOk()->assertDontSee('Take payment')->assertDontSee('Cancel invoice');
        $this->get(route('invoices.create'))->assertForbidden();
        $this->get(route('invoices.settings.edit'))->assertForbidden();
        $this->post(route('invoices.preview'), $this->draft($subscriber->account_number))->assertForbidden();
        $this->post(route('invoices.store'), $this->draft($subscriber->account_number))->assertForbidden();
        $this->post(route('invoices.renewal'), ['renewal_account_number' => $subscriber->account_number])->assertForbidden();
        $this->post(route('invoices.cancel', $invoice))->assertForbidden();
        $this->post(route('invoices.payments.store', $invoice), ['method' => 'cash', 'amount' => '100'])->assertForbidden();

        $this->actingAs($this->member('finance'))->get(route('invoices.create'))->assertOk();
    }

    public function test_other_accounts_invoices_are_hidden(): void
    {
        $other = $this->makeAccount('Other');
        $foreignSubscriber = $this->subscriber(['name' => 'Foreign Person'], $other);
        $foreign = $this->invoice($foreignSubscriber);

        $this->actingAs($this->owner)->get(route('invoices.index'))->assertOk()->assertDontSee('Foreign Person');
        $this->get(route('invoices.index', ['subscriber_id' => $foreignSubscriber->id]))->assertSessionHasErrors('subscriber_id');
        $this->get(route('invoices.create', ['subscriber_id' => $foreignSubscriber->id]))->assertSessionHasErrors('subscriber_id');
        $this->get(route('invoices.show', $foreign))->assertNotFound();
        $this->get(route('invoices.pdf', $foreign))->assertNotFound();
        $this->post(route('invoices.cancel', $foreign))->assertNotFound();
        $this->post(route('invoices.payments.store', $foreign), ['method' => 'cash', 'amount' => '100'])->assertNotFound();
        $this->post(route('invoices.preview'), $this->draft($foreignSubscriber->account_number))->assertSessionHasErrors('account_number');
        $this->post(route('invoices.renewal'), ['renewal_account_number' => $foreignSubscriber->account_number])->assertSessionHasErrors('renewal_account_number');
    }
}
