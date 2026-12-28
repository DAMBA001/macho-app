<?php

namespace Tests\Feature\Invoicing;

use App\Contracts\Messenger;
use App\Enums\MessageEvent;
use App\Models\Message;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReceiptTest extends TestCase
{
    use CreatesInvoices, RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoicing();
        $this->owner = $this->member();
    }

    private function confirmed(): Payment
    {
        return $this->pay($this->invoice($this->subscriber(['name' => 'Grace Achieng'])), 50000);
    }

    public function test_confirmed_payments_have_a_receipt_and_pdf(): void
    {
        $this->account->update(['brand_name' => 'Fast Net']);
        $payment = $this->confirmed();

        $this->actingAs($this->owner)->get(route('payments.show', $payment))->assertSee(route('receipts.show', $payment), false);
        $this->get(route('receipts.show', $payment))
            ->assertOk()->assertSee('Fast Net')->assertSee('Grace Achieng')->assertSee($payment->receipt_number)->assertSee('UGX 50,000');

        $pdf = $this->get(route('receipts.pdf', $payment))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_unconfirmed_payments_have_no_receipt(): void
    {
        $pending = Payment::factory()->create();
        $reversed = $this->payments()->reverse($this->confirmed(), 'Mistake');
        $this->actingAs($this->owner);

        foreach ([$pending, $reversed] as $payment) {
            $this->get(route('receipts.show', $payment))->assertNotFound();
            $this->get(route('receipts.pdf', $payment))->assertNotFound();
            $this->post(route('receipts.resend', $payment))->assertNotFound();
        }
    }

    public function test_receipts_can_be_resent_by_sms(): void
    {
        $payment = $this->confirmed();
        $before = Message::query()->count();
        $token = (string) Str::uuid();

        $this->actingAs($this->owner)->post(route('receipts.resend', $payment), ['submission_token' => $token])->assertSessionHas('success');
        $this->post(route('receipts.resend', $payment), ['submission_token' => $token])->assertSessionHas('success');

        $this->assertSame($before + 1, Message::query()->count());
        $message = Message::query()->latest('id')->first();
        $this->assertSame(MessageEvent::PaymentReceived->value, $message->event);
        $this->assertStringContainsString('UGX 50,000', $message->body);
        $this->assertGreaterThan(0, $this->audited('receipt.resent'));
    }

    public function test_resending_passes_the_amount_and_reference(): void
    {
        $payment = $this->confirmed();

        $this->mock(Messenger::class)->shouldReceive('notify')->once()
            ->withArgs(fn ($subscriber, $event, $variables) => $subscriber->id === $payment->subscriber_id
                && $event === MessageEvent::PaymentReceived
                && $variables === ['amount' => 'UGX 50,000', 'reference' => $payment->receipt_number])
            ->andReturnNull();

        $this->actingAs($this->owner)->post(route('receipts.resend', $payment))->assertSessionHas('error');
        $this->assertSame(0, $this->audited('receipt.resent'));
    }

    public function test_receipts_without_a_subscriber_cannot_be_resent(): void
    {
        $payment = Payment::factory()->confirmed()->create();

        $this->actingAs($this->owner)->get(route('receipts.show', $payment))->assertOk()->assertSee('no subscriber with a phone number');
        $this->get(route('receipts.pdf', $payment))->assertOk();
        $this->post(route('receipts.resend', $payment))->assertSessionHas('error');
    }

    public function test_receipt_permissions_and_tenancy(): void
    {
        $payment = $this->confirmed();

        $this->actingAs($this->member('sales'))->get(route('receipts.show', $payment))->assertForbidden();
        $this->get(route('receipts.pdf', $payment))->assertForbidden();
        $this->post(route('receipts.resend', $payment))->assertForbidden();

        $other = $this->makeAccount('Other');
        $foreign = $this->as($other, fn () => Payment::factory()->confirmed()->create());

        $this->actingAs($this->owner)->get(route('receipts.show', $foreign))->assertNotFound();
        $this->get(route('receipts.pdf', $foreign))->assertNotFound();
        $this->post(route('receipts.resend', $foreign))->assertNotFound();

        Gate::before(fn ($user, string $ability) => $ability === 'messages.send' ? false : null);
        $this->actingAs($this->member('support'))->get(route('receipts.show', $payment))->assertOk()->assertDontSee('Resend by SMS');
        $this->post(route('receipts.resend', $payment))->assertForbidden();
    }
}
