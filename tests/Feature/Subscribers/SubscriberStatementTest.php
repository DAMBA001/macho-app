<?php

namespace Tests\Feature\Subscribers;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Invoicing\BillingDocuments;
use App\Services\Subscribers\SubscriberStatement;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriberStatementTest extends TestCase
{
    use CreatesSubscriberAccount, RefreshDatabase;

    private Account $account;

    private User $owner;

    private Subscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-20 09:00:00', 'UTC'));
        $this->account = $this->account('Acme', ['timezone' => 'Africa/Kampala', 'currency' => 'UGX', 'terms' => '<b>Pay early</b>']);
        $this->owner = $this->member($this->account);
        $this->useTenant($this->account);
        $this->subscriber = Subscriber::factory()->create(['name' => 'Grace Nakato']);
    }

    public function test_the_statement_lists_only_this_subscribers_records_in_the_period(): void
    {
        $other = Subscriber::factory()->create();
        $inside = CarbonImmutable::parse('2027-01-01 21:30:00', 'UTC'); // 2 Jan in Kampala
        $before = CarbonImmutable::parse('2027-01-01 20:30:00', 'UTC');

        $invoice = Invoice::factory()->renewal($this->subscriber)->create(['number' => 'INV-IN', 'issued_at' => $inside]);
        Invoice::factory()->renewal($this->subscriber)->create(['number' => 'INV-OLD', 'issued_at' => $before]);
        Invoice::factory()->renewal($other)->create(['number' => 'INV-OTHER', 'issued_at' => $inside]);

        $payment = Payment::factory()->confirmed()->create(['subscriber_id' => $this->subscriber->id, 'confirmed_at' => $inside, 'receipt_number' => 'RCPT-IN']);
        Payment::factory()->confirmed()->create(['subscriber_id' => $this->subscriber->id, 'confirmed_at' => $before]);
        Payment::factory()->failed()->create(['subscriber_id' => $this->subscriber->id]);
        Payment::factory()->confirmed()->create(['subscriber_id' => $other->id, 'confirmed_at' => $inside]);

        $this->entry($this->subscriber, $inside, 'ledger-in', $payment);
        $this->entry($this->subscriber, $before, 'ledger-old');
        $this->entry($other, $inside, 'ledger-other');

        $data = app(SubscriberStatement::class)->build($this->subscriber, '2027-01-02', '2027-01-20', true);

        $this->assertSame([$invoice->id], $data['sections']['invoices']['rows']->pluck('id')->all());
        $this->assertSame([$payment->id], $data['sections']['payments']['rows']->pluck('id')->all());
        $this->assertSame(['ledger-in'], $data['sections']['ledger']['rows']->pluck('description')->all());
        $this->assertSame(50000, $data['totals']['ledger'][0]->minor);

        $data['brand'] = app(BillingDocuments::class)->brand($this->account);
        $html = view('subscribers.pdf.statement', $data)->render();
        $this->assertStringContainsString('INV-IN', $html);
        $this->assertStringContainsString('RCPT-IN', $html);
        $this->assertStringContainsString('ledger-in', $html);
        $this->assertStringContainsString('Net ledger', $html);
        $this->assertStringContainsString('&lt;b&gt;Pay early&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('INV-OLD', $html);
    }

    public function test_staff_download_the_statement_pdf(): void
    {
        Invoice::factory()->renewal($this->subscriber)->create();

        $this->actingAs($this->owner)->get(route('subscribers.show', $this->subscriber))
            ->assertOk()->assertSee('Download statement')->assertSee('value="2027-01-20"', false);

        $response = $this->get(route('subscribers.statement', [$this->subscriber, 'from' => '2027-01-01', 'to' => '2027-01-20']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());

        $this->useTenant($this->account);
        $this->assertSame('2027-01-01', AuditLog::query()->where('action', 'subscriber.statement_downloaded')->sole()->context['from']);
    }

    public function test_invalid_periods_return_to_the_subscriber_page(): void
    {
        $this->actingAs($this->owner);

        foreach ([
            [['from' => '2027-01-10', 'to' => '2027-01-01'], 'to'],
            [['from' => '2025-01-01', 'to' => '2027-01-01'], 'to'],
            [['from' => 'soon', 'to' => '2027-01-01'], 'from'],
            [[], 'from'],
        ] as [$query, $field]) {
            $this->get(route('subscribers.statement', [$this->subscriber, ...$query]))
                ->assertRedirect(route('subscribers.show', $this->subscriber))
                ->assertSessionHasErrors($field, errorBag: 'statement');
            $this->get(route('subscribers.show', $this->subscriber))->assertOk();
        }
    }

    public function test_long_sections_are_truncated(): void
    {
        config(['subscribers.statement.max_rows' => 1]);
        Invoice::factory()->count(2)->renewal($this->subscriber)->create();

        $data = app(SubscriberStatement::class)->build($this->subscriber, '2027-01-01', '2027-01-20', false);

        $this->assertCount(1, $data['sections']['invoices']['rows']);
        $this->assertTrue($data['sections']['invoices']['truncated']);
        $this->assertNull($data['totals']);
    }

    public function test_statements_need_payment_access_and_stay_in_their_account(): void
    {
        $query = ['from' => '2027-01-01', 'to' => '2027-01-20'];

        $this->actingAs($this->member($this->account, 'viewer'));
        $this->get(route('subscribers.show', $this->subscriber))->assertOk()->assertDontSee('Download statement');
        $this->get(route('subscribers.statement', [$this->subscriber, ...$query]))->assertForbidden();

        $this->actingAs($this->member($this->account, 'support'))
            ->get(route('subscribers.statement', [$this->subscriber, ...$query]))
            ->assertOk();

        $foreign = app(TenantContext::class)->runAs($this->account('Rival'), fn () => Subscriber::factory()->create());
        $this->actingAs($this->owner)->get(route('subscribers.statement', [$foreign, ...$query]))->assertNotFound();
    }

    private function entry(Subscriber $subscriber, CarbonImmutable $at, string $description, ?Payment $payment = null): void
    {
        LedgerEntry::query()->create([
            'account_id' => $this->account->id,
            'subscriber_id' => $subscriber->id,
            'payment_id' => $payment?->id,
            'type' => 'payment',
            'amount_minor' => 50000,
            'currency' => 'UGX',
            'idempotency_key' => $description,
            'description' => $description,
            'occurred_at' => $at,
        ]);
    }
}
