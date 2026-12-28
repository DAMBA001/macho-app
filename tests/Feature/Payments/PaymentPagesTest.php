<?php

namespace Tests\Feature\Payments;

use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Models\AuditLog;
use App\Models\Integration;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentPagesTest extends TestCase
{
    use CreatesPayments, RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPayments();
        $this->owner = $this->member();
    }

    private function payment(array $attributes = [], $account = null): Payment
    {
        return $this->as($account ?? $this->account, fn () => Payment::factory()->create($attributes));
    }

    private function form(array $overrides = []): array
    {
        return $overrides + [
            'method' => 'cash',
            'purpose' => 'renewal',
            'amount' => '50,000',
            'renews_service' => '1',
            'submission_token' => (string) Str::uuid(),
        ];
    }

    public function test_every_staff_route_has_a_permission(): void
    {
        $routes = collect(Route::getRoutes())->filter(fn ($route) => str_starts_with((string) $route->getName(), 'payments.'));
        $this->assertCount(8, $routes);

        foreach ($routes as $route) {
            $this->assertTrue(collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'can:')), $route->getName());
        }
    }

    public function test_list_shows_filters_and_totals(): void
    {
        $subscriber = $this->subscriber(['name' => 'Grace Achieng']);
        $this->payment(['subscriber_id' => $subscriber->id, 'amount_minor' => 20000]);
        $this->payment(['amount_minor' => 30000]);
        $this->payment(['status' => PaymentStatus::Confirmed, 'confirmed_at' => now(), 'amount_minor' => 70000, 'receipt_number' => 'RCT-X']);

        $this->actingAs($this->owner)->get(route('payments.index'))
            ->assertOk()
            ->assertSee('Grace Achieng')
            ->assertSee('UGX 50,000')
            ->assertSee('UGX 70,000')
            ->assertSee('Mobile money payments are simulated.')
            ->assertSee('data-payments-live', false);

        $this->get(route('payments.index', ['status' => 'confirmed']))->assertOk()->assertSee('RCT-X')->assertDontSee('Grace Achieng');
        $this->get(route('payments.index', ['q' => 'achieng']))->assertOk()->assertSee('Grace Achieng')->assertDontSee('RCT-X');
        $this->get(route('payments.index', ['subscriber_id' => $subscriber->id]))->assertOk()->assertSee('Grace Achieng')->assertDontSee('RCT-X');
        $this->get(route('payments.index', ['from' => '2001-01-01', 'to' => '2001-01-02']))->assertOk()->assertSee('No matching payments');
    }

    public function test_revenue_totals_need_revenue_view(): void
    {
        $this->payment(['amount_minor' => 20000]);
        $this->payment(['amount_minor' => 30000]);

        $this->actingAs($this->member('support'))->get(route('payments.index'))
            ->assertOk()
            ->assertSee('2 pending payments')
            ->assertDontSee('UGX 50,000')
            ->assertDontSee('Confirmed revenue')
            ->assertDontSee(route('payments.create'));
    }

    public function test_permissions_guard_payment_actions(): void
    {
        $payment = $this->payment(['status' => PaymentStatus::Confirmed, 'confirmed_at' => now()]);

        $this->actingAs($this->member('viewer'))->get(route('payments.index'))->assertForbidden();

        $support = $this->member('support');
        $this->actingAs($support)->get(route('payments.show', $payment))->assertOk()->assertDontSee('Reverse payment');
        $this->get(route('payments.create'))->assertForbidden();
        $this->post(route('payments.store'), $this->form())->assertForbidden();
        $this->post(route('payments.refresh', $payment))->assertForbidden();
        $this->post(route('payments.reverse', $payment), ['reason' => 'x'])->assertForbidden();

        $this->actingAs($this->member('finance'))->get(route('payments.gateway.edit'))->assertForbidden();
        $this->put(route('payments.gateway.update'), ['enabled' => 1])->assertForbidden();
    }

    public function test_other_accounts_payments_are_hidden(): void
    {
        $other = $this->makeAccount('Other');
        $foreign = $this->payment(['receipt_number' => 'FOREIGN-1', 'status' => PaymentStatus::Confirmed], $other);
        $foreignSubscriber = $this->subscriber([], $other);
        $foreignPackage = $this->package([], $other);
        $mine = $this->subscriber();

        $this->actingAs($this->owner)->get(route('payments.index'))->assertOk()->assertDontSee('FOREIGN-1');
        $this->get(route('payments.show', $foreign))->assertNotFound();
        $this->post(route('payments.refresh', $foreign))->assertNotFound();
        $this->post(route('payments.reverse', $foreign), ['reason' => 'x'])->assertNotFound();
        $this->get(route('payments.index', ['subscriber_id' => $foreignSubscriber->id]))->assertSessionHasErrors('subscriber_id');
        $this->post(route('payments.store'), $this->form(['subscriber_id' => $foreignSubscriber->id]))->assertSessionHasErrors('subscriber_id');
        $this->post(route('payments.store'), $this->form(['account_number' => $foreignSubscriber->account_number]))->assertSessionHasErrors('account_number');
        $this->post(route('payments.store'), $this->form(['account_number' => $mine->account_number, 'package_id' => $foreignPackage->id]))->assertSessionHasErrors('package_id');
    }

    public function test_staff_can_record_a_cash_payment(): void
    {
        $subscriber = $this->subscriber();

        $this->actingAs($this->owner)->get(route('payments.create', ['subscriber_id' => $subscriber->id]))
            ->assertOk()->assertSee($subscriber->account_number);

        $form = $this->form(['account_number' => $subscriber->account_number, 'note' => 'Paid at office']);
        $this->post(route('payments.store'), $form)->assertSessionHasNoErrors();
        $this->post(route('payments.store'), $form)->assertSessionHasNoErrors();

        $payment = Payment::query()->sole();
        $this->assertSame(PaymentStatus::Confirmed, $payment->status);
        $this->assertSame(50000, $payment->amount_minor);
        $this->assertSame($this->owner->id, $payment->recorded_by);
        $this->assertNotNull($payment->applied_at);

        $this->get(route('payments.show', $payment))->assertOk()
            ->assertSee('Paid at office')
            ->assertSee('Subscriber service renewed')
            ->assertSee('Reverse payment');
    }

    public function test_installation_payments_do_not_renew(): void
    {
        $subscriber = $this->subscriber();
        $this->subscriberService->shouldNotReceive('renew');

        $this->actingAs($this->owner)->post(route('payments.store'), $this->form([
            'method' => 'bank', 'purpose' => 'installation', 'account_number' => $subscriber->account_number,
        ]))->assertSessionHasNoErrors();

        $payment = Payment::query()->sole();
        $this->assertSame(PaymentPurpose::Installation, $payment->purpose);
        $this->assertFalse($payment->renews_service);
    }

    public function test_staff_can_send_and_check_a_simulated_prompt(): void
    {
        $subscriber = $this->subscriber();
        $form = $this->form(['method' => 'mobile_money', 'account_number' => $subscriber->account_number, 'payer_phone' => '0700123456']);

        $this->actingAs($this->owner)->post(route('payments.store'), $form)->assertSessionHasNoErrors();
        $this->post(route('payments.store'), $form)->assertSessionHasNoErrors();

        $payment = Payment::query()->sole();
        $this->get(route('payments.show', $payment))->assertOk()->assertSee('This is a simulated payment.');

        $this->post(route('payments.refresh', $payment))->assertRedirect(route('payments.show', $payment));
        $this->assertSame(PaymentStatus::Confirmed, $payment->fresh()->status);
    }

    public function test_invalid_input_is_reported(): void
    {
        $this->actingAs($this->owner);
        $this->post(route('payments.store'), $this->form(['amount' => 'abc']))->assertSessionHasErrors('amount');
        $this->post(route('payments.store'), $this->form())->assertSessionHasErrors('account_number');
        $this->post(route('payments.store'), $this->form(['method' => 'mobile_money', 'purpose' => 'other']))->assertSessionHasErrors('payer_phone');
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_reversal_needs_reconfirmation(): void
    {
        $payment = $this->manual($this->subscriber());

        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->post(route('payments.reverse', $payment), ['reason' => 'Mistake'])
            ->assertRedirect(route('password.confirm'));
        $this->assertSame(PaymentStatus::Confirmed, $payment->fresh()->status);

        $this->actingAs($this->owner)->post(route('payments.reverse', $payment), ['reason' => 'Mistake'])->assertSessionHas('success');
        $this->get(route('payments.show', $payment))->assertSee('Reversed: Mistake')->assertSee('UGX -50,000');
    }

    public function test_gateway_settings_store_credentials_without_showing_them(): void
    {
        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->get(route('payments.gateway.edit'))->assertRedirect(route('password.confirm'));

        $this->actingAs($this->owner)->get(route('payments.gateway.edit'))->assertOk()->assertSee('Simulator.');

        $credentials = $this->iotecCredentials();
        $this->put(route('payments.gateway.update'), $credentials + ['enabled' => '1'])->assertSessionHasNoErrors();

        $integration = Integration::query()->where('provider', 'iotec')->sole();
        $this->assertSame($credentials, $integration->credentials);
        $this->assertStringNotContainsString('test-secret-value', DB::table('integrations')->where('id', $integration->id)->value('credentials'));

        $page = $this->get(route('payments.gateway.edit'))->assertOk()->assertSee($integration->callback_key);
        foreach ($credentials as $value) {
            $page->assertDontSee($value);
        }

        $audit = AuditLog::query()->where('action', 'payment_gateway.updated')->sole();
        $this->assertStringNotContainsString('test-secret-value', json_encode($audit->toArray()));

        $this->put(route('payments.gateway.update'), ['enabled' => '1', 'client_id' => 'new-client'])->assertSessionHasNoErrors();
        $this->assertSame(['client_id' => 'new-client'] + $credentials, $integration->fresh()->credentials);

        $this->put(route('payments.gateway.update'), ['enabled' => '1', 'client_secret' => 'leaky', 'wallet_id' => 'bad'])
            ->assertSessionHasErrors('wallet_id')
            ->assertSessionMissing('_old_input.client_secret');

        $this->put(route('payments.gateway.update'), ['enabled' => '1', 'clear_credentials' => '1'])->assertSessionHasNoErrors();
        $this->assertNull($integration->fresh()->credentials);

        $this->put(route('payments.gateway.update'), ['enabled' => '1', 'client_id' => 'only-one'])
            ->assertSessionHasErrors(['client_secret', 'wallet_id']);
    }

    public function test_archived_packages_still_show_on_payments(): void
    {
        $subscriber = $this->subscriber();
        $package = $subscriber->package;
        $payment = $this->manual($subscriber);
        $package->delete();

        $this->actingAs($this->owner)->get(route('payments.show', $payment))->assertOk()->assertSee($package->name.' (archived)');
        $this->get(route('payments.create'))->assertOk()->assertDontSee($package->name);
    }
}
