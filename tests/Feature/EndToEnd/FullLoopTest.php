<?php

namespace Tests\Feature\EndToEnd;

use App\Enums\MessageStatus;
use App\Enums\PaymentStatus;
use App\Models\AccessAttempt;
use App\Models\LedgerEntry;
use App\Models\Message;
use App\Models\NetworkSession;
use App\Models\Payment;
use App\Models\ServiceExtension;
use App\Models\Subscription;
use App\Services\Sessions\DisconnectTransport;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FullLoopTest extends TestCase
{
    use DrivesOperator, RefreshDatabase;

    // Use the trial subscription that registration creates.
    protected bool $subscribeNewAccounts = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOperator();
    }

    public function test_a_new_operator_goes_from_signup_to_payment_access_and_expiry(): void
    {
        $this->registerOperator();
        $this->assertSame('UGX', $this->account->currency);
        $this->assertSame('trial', $this->as($this->account, fn () => Subscription::query()->sole()->status));

        $this->package = $this->createPackage();
        $this->assertSame(50000, $this->package->price_minor);
        $this->get(route('packages.index'))->assertOk()->assertSee('Home Fibre');

        $this->connectRouter();
        $this->radius('client', [])->assertOk();

        $this->subscriber = $this->createSubscriber();
        $this->assertFalse($this->subscriber->hasAccess());
        $this->authorize($this->subscriber)->assertUnauthorized();

        $payment = $this->startPayment($this->subscriber);
        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertSame(0, $this->as($this->account, fn () => LedgerEntry::query()->count()));
        $this->authorize($this->subscriber)->assertUnauthorized();

        $deliver = $this->simulatorCallback($payment);
        $deliver()->assertSuccessful();
        $deliver()->assertSuccessful();

        $ledger = $this->as($this->account, function () use ($payment) {
            $this->assertSame(PaymentStatus::Confirmed, Payment::query()->sole()->status);
            $this->assertSame(1, LedgerEntry::query()->count());
            $this->assertSame(1, ServiceExtension::query()->count());

            $message = Message::query()->where('event', 'payment_received')->sole();
            $this->assertSame(MessageStatus::Delivered, $message->status);
            $this->assertSame($this->subscriber->id, $message->subscriber_id);

            $this->subscriber = $this->subscriber->fresh();
            $this->assertTrue($this->subscriber->expires_at->equalTo(now()->addDay()));

            $total = (int) LedgerEntry::query()->sum('amount_minor');
            $this->assertSame($payment->amount_minor, $total);

            return $total;
        });

        $this->authorize($this->subscriber)->assertOk()
            ->assertJsonPath('reply:Mikrotik-Rate-Limit.value.0', '5000k/10000k');
        $this->accounting($this->subscriber, 'Start')->assertNoContent();

        $session = $this->as($this->account, fn () => NetworkSession::query()->online()->sole());
        $this->get(route('sessions.index'))->assertOk()
            ->assertSee('alice')
            ->assertSee('10.10.0.5')
            ->assertSee(route('sessions.disconnect', $session->id), false);

        $this->getJson(route('analytics.dashboard'))->assertOk()
            ->assertJsonPath('figures.revenue_today.value', $ledger)
            ->assertJsonPath('figures.revenue_month.value', $ledger);
        $this->get(route('dashboard'))->assertOk()->assertSee((new Money($ledger, 'UGX'))->format());

        $this->travelTo($this->subscriber->expires_at->copy()->subMinute());
        $this->accounting($this->subscriber, 'Interim-Update', extra: ['Acct-Input-Octets' => 400, 'Acct-Output-Octets' => 600])->assertNoContent();
        $this->runSchedule('sessions:expire-subscribers');
        $this->assertNull($this->as($this->account, fn () => $session->fresh()->stopped_at));

        $this->travelTo($this->subscriber->expires_at->copy()->addMinute());
        $this->runSchedule('sessions:expire-subscribers');

        $closed = $this->as($this->account, fn () => $session->fresh());
        $this->assertNotNull($closed->stopped_at);
        $this->assertSame(NetworkSession::DISCONNECTED, $closed->terminate_cause);
        $this->assertSame([$session->id], app(DisconnectTransport::class)->sessionIds());

        $this->authorize($this->subscriber)->assertUnauthorized();
        $this->assertSame('expired', $this->as($this->account, fn () => AccessAttempt::query()->latest('id')->firstOrFail()->reason));

        $this->returnToConsole();
        $this->get(route('sessions.index'))->assertOk()->assertDontSee(route('sessions.disconnect', $session->id), false);
        $this->get(route('sessions.index', ['state' => 'ended']))->assertOk()->assertSee('10.10.0.5');
    }

    public function test_a_repeated_callback_for_a_second_payment_renews_once_more(): void
    {
        $this->registerOperator();
        $this->package = $this->createPackage();
        $this->connectRouter();
        $this->subscriber = $this->createSubscriber();

        foreach ([1, 2] as $round) {
            $payment = $this->startPayment($this->subscriber);
            $deliver = $this->simulatorCallback($payment);
            $deliver()->assertSuccessful();
            $deliver()->assertSuccessful();

            $this->as($this->account, function () use ($round) {
                $this->assertSame($round, LedgerEntry::query()->count());
                $this->assertSame($round, ServiceExtension::query()->count());
                $this->assertSame($round, Message::query()->where('event', 'payment_received')->count());
                $this->assertTrue($this->subscriber->fresh()->expires_at->equalTo(now()->addDays($round)));
            });
        }
    }
}
