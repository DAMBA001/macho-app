<?php

namespace Tests\Feature\Payments;

use App\Enums\PaymentStatus;
use App\Jobs\Payments\PollPayment;
use App\Jobs\Payments\SettleSimulatedPayment;
use App\Models\Integration;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Services\Payments\GatewayRegistry;
use App\Services\Payments\Gateways\SimulatorGateway;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PaymentGatewayTest extends TestCase
{
    use CreatesPayments, RefreshDatabase;

    private const COLLECTION = '3fa85f64-5717-4562-b3fc-2c963f66afa6';

    private array $collection = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPayments();
        Http::preventStrayRequests();
    }

    private function fakeIotec(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/connect/token')) {
                return Http::response(['access_token' => 'token-abc', 'expires_in' => 300]);
            }

            if (str_ends_with($request->url(), '/collections/collect')) {
                $this->collection = [
                    'id' => self::COLLECTION,
                    'status' => 'Pending',
                    'externalId' => $request['externalId'],
                    'walletId' => $request['walletId'],
                    'amount' => $request['amount'],
                    'currency' => $request['currency'],
                    'payer' => $request['payer'],
                ];

                return Http::response(['id' => self::COLLECTION, 'status' => 'Pending']);
            }

            return Http::response($this->collection);
        });
    }

    private function iotecCallback(Integration $integration, array $body, ?string $secret = 'callback-secret-value-123')
    {
        $this->useTenant(null);
        $headers = $secret === null ? [] : ['X-Callback-Secret' => $secret];
        $response = $this->postJson(route('api.callbacks.payments', $integration->callback_key), $body, $headers);
        $this->useTenant($this->account);

        return $response;
    }

    private function simulatedCallback(Integration $integration, array $payload, bool $signed = true)
    {
        $request = app(SimulatorGateway::class)->signedRequest($integration, $payload);
        $this->useTenant(null);
        $response = $this->call('POST', route('api.callbacks.payments', $integration->callback_key), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SIMULATOR_SIGNATURE' => $signed ? $request->header('X-Simulator-Signature') : 'bad',
        ], $request->getContent());
        $this->useTenant($this->account);

        return $response;
    }

    private function simulatorPayload(Payment $payment, array $overrides = []): array
    {
        return $overrides + [
            'reference' => $payment->reference,
            'status' => 'confirmed',
            'provider_reference' => $payment->provider_reference,
            'amount_minor' => $payment->amount_minor,
            'currency' => $payment->currency,
        ];
    }

    public function test_iotec_is_used_with_account_credentials(): void
    {
        $integration = $this->iotecIntegration();
        $this->fakeIotec();

        $payment = $this->service()->initiate($this->request($this->subscriber()));

        $this->assertSame('iotec', $payment->provider);
        $this->assertSame($integration->id, $payment->integration_id);
        $this->assertSame(self::COLLECTION, $payment->provider_reference);
        $this->assertSame(PaymentStatus::Pending, $payment->status);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/collections/collect')
            && $r->hasHeader('Authorization', 'Bearer token-abc')
            && $r['currency'] === 'ITX'
            && $r['amount'] === 50000
            && $r['payer'] === '256700123456'
            && $r['externalId'] === $payment->reference);
    }

    public function test_iotec_is_used_with_environment_credentials(): void
    {
        foreach ($this->iotecCredentials() as $field => $value) {
            config(['payments.iotec.'.$field => $value]);
        }
        $this->fakeIotec();

        $payment = $this->service()->initiate($this->request($this->subscriber()));

        $this->assertSame('iotec', $payment->provider);
        $this->assertNull($payment->integration->credentials);
    }

    public function test_iotec_callback_is_verified_against_the_provider(): void
    {
        $integration = $this->iotecIntegration();
        $this->fakeIotec();
        $payment = $this->service()->initiate($this->request($this->subscriber()));

        $this->iotecCallback($integration, ['id' => self::COLLECTION, 'externalId' => $payment->reference], 'wrong')->assertUnauthorized();
        $this->iotecCallback($integration, ['id' => self::COLLECTION], null)->assertUnauthorized();
        $this->assertContains('callback_rejected', $this->eventTypes($payment));

        // A forged success in the body does nothing while iOtec still says pending.
        $this->iotecCallback($integration, ['id' => self::COLLECTION, 'status' => 'Success'])->assertOk();
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);

        $this->collection['status'] = 'Success';
        $this->collection['vendorTransactionId'] = 'MP123';
        $this->iotecCallback($integration, ['id' => self::COLLECTION])->assertOk();
        $this->iotecCallback($integration, ['id' => self::COLLECTION])->assertOk();

        $payment->refresh();
        $this->assertSame(PaymentStatus::Confirmed, $payment->status);
        $this->assertSame('MP123', $payment->receipt_number);
        $this->assertSame(1, LedgerEntry::query()->count());
        $this->assertContains('callback_verified', $this->eventTypes($payment));
        $this->assertContains('callback_processed', $this->eventTypes($payment));
    }

    public function test_iotec_results_in_another_currency_are_rejected(): void
    {
        $integration = $this->iotecIntegration();
        $this->fakeIotec();
        $payment = $this->service()->initiate($this->request($this->subscriber()));

        $this->collection = ['status' => 'Success', 'currency' => 'USD'] + $this->collection;

        $this->iotecCallback($integration, ['id' => self::COLLECTION])->assertStatus(422);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
    }

    public function test_iotec_refusal_fails_the_payment_and_outages_leave_it_pending(): void
    {
        $this->iotecIntegration();
        $status = 400;
        Http::fake(function (Request $request) use (&$status) {
            return str_contains($request->url(), '/connect/token')
                ? Http::response(['access_token' => 't', 'expires_in' => 300])
                : Http::response(['message' => 'Invalid wallet'], $status);
        });

        $refused = $this->service()->initiate($this->request($this->subscriber()));
        $this->assertSame(PaymentStatus::Failed, $refused->status);
        $this->assertStringContainsString('Invalid wallet', $refused->failure_reason);

        $status = 500;
        $unknown = $this->service()->initiate($this->request($this->subscriber()));
        $this->assertSame(PaymentStatus::Pending, $unknown->fresh()->status);
    }

    public function test_simulator_callbacks_need_a_valid_signature(): void
    {
        $payment = $this->service()->initiate($this->request($this->subscriber()));
        $integration = $payment->integration;

        $this->simulatedCallback($integration, $this->simulatorPayload($payment), false)->assertUnauthorized();
        $this->simulatedCallback($integration, $this->simulatorPayload($payment, ['amount_minor' => 1]))->assertStatus(422);
        $this->simulatedCallback($integration, $this->simulatorPayload($payment))->assertOk();
        $this->simulatedCallback($integration, $this->simulatorPayload($payment))->assertOk();

        $this->assertSame(PaymentStatus::Confirmed, $payment->fresh()->status);
        $this->assertSame(1, LedgerEntry::query()->count());
    }

    public function test_a_callback_cannot_reach_another_accounts_payment(): void
    {
        $other = $this->makeAccount('Other');
        $foreign = $this->as($other, fn () => $this->service()->initiate($this->request($this->subscriber([], $other))));
        $mine = app(GatewayRegistry::class)->active();

        $this->simulatedCallback($mine, $this->simulatorPayload($foreign))->assertNotFound();
        $this->assertSame(PaymentStatus::Pending, $this->as($other, fn () => $foreign->fresh()->status));
    }

    public function test_provider_collections_match_by_account_number(): void
    {
        $subscriber = $this->subscriber(['account_number' => 'SUB-000100']);
        $integration = app(GatewayRegistry::class)->active();
        $payload = [
            'reference' => 'SUB-000100',
            'status' => 'confirmed',
            'provider_reference' => 'ext-1',
            'amount_minor' => 50000,
            'currency' => 'UGX',
        ];

        $this->simulatedCallback($integration, $payload)->assertOk();
        $this->simulatedCallback($integration, $payload)->assertOk();

        $payment = Payment::query()->sole();
        $this->assertSame($subscriber->id, $payment->subscriber_id);
        $this->assertSame(PaymentStatus::Confirmed, $payment->status);
        $this->assertNotNull($payment->applied_at);
        $this->assertSame(1, LedgerEntry::query()->count());
    }

    public function test_unknown_callbacks_are_refused_and_throttled(): void
    {
        config(['payments.callbacks.per_ip_per_minute' => 2]);

        $this->postJson('/api/callbacks/payments/not-a-uuid')->assertNotFound();
        $this->postJson('/api/callbacks/payments/3fa85f64-5717-4562-b3fc-2c963f66afa6')->assertNotFound();
        $this->postJson('/api/callbacks/payments/not-a-uuid')->assertStatus(429);
    }

    public function test_simulator_settles_through_the_callback_path(): void
    {
        config(['payments.simulator.auto_settle' => true]);
        Queue::fake();

        $payment = $this->service()->initiate($this->request($this->subscriber()));

        Queue::assertPushedOn('payments', SettleSimulatedPayment::class);
        $this->useTenant(null);
        app()->call([new SettleSimulatedPayment($this->account->id, $payment->id), 'handle']);
        $this->useTenant($this->account);

        $this->assertSame(PaymentStatus::Confirmed, $payment->fresh()->status);
        $this->assertContains('callback_verified', $this->eventTypes($payment));
    }

    public function test_pending_payments_are_polled_on_the_payments_queue(): void
    {
        $other = $this->makeAccount('Other');
        $mine = $this->service()->initiate($this->request($this->subscriber()));
        $theirs = $this->as($other, fn () => $this->service()->initiate($this->request($this->subscriber([], $other))));
        Payment::factory()->create();
        $this->travel(2)->minutes();

        $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'payments:poll-pending');
        $this->assertNotNull($event);

        Queue::fake();
        $this->useTenant(null);
        $event->run($this->app);

        Queue::assertPushed(PollPayment::class, 2);
        Queue::assertPushedOn('payments', PollPayment::class, fn ($job) => $job->paymentId === $theirs->id && $job->accountId === $other->id);

        app()->call([new PollPayment($other->id, $theirs->id), 'handle']);
        $this->assertSame(PaymentStatus::Confirmed, $this->as($other, fn () => $theirs->fresh()->status));
        $this->assertSame(PaymentStatus::Pending, $this->as($this->account, fn () => $mine->fresh()->status));
    }

    public function test_a_switched_off_gateway_takes_no_payments(): void
    {
        $this->iotecIntegration()->update(['is_active' => false]);

        $this->assertNull(app(GatewayRegistry::class)->activeProvider());
    }
}
