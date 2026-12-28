<?php

namespace Tests\Feature\Subscribers;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Package;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Payments\PaymentPackages;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriberDiscountTest extends TestCase
{
    use CreatesSubscriberAccount, RefreshDatabase;

    private Account $account;

    private User $owner;

    private Subscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00:00', 'UTC'));
        $this->account = $this->account('Acme', ['timezone' => 'Africa/Kampala', 'currency' => 'UGX']);
        $this->owner = $this->member($this->account);
        $this->useTenant($this->account);
        $this->subscriber = Subscriber::factory()->create();
    }

    public function test_staff_set_and_remove_discounts(): void
    {
        $this->actingAs($this->owner)->get(route('subscribers.show', $this->subscriber))->assertOk()->assertSee('No discount is set.');

        $this->put(route('subscribers.discount', $this->subscriber), [
            'discount_type' => 'percent', 'discount_amount' => '12.5', 'discount_ends_on' => '2027-01-31',
        ])->assertRedirect(route('subscribers.show', $this->subscriber))->assertSessionHas('success');

        $fresh = $this->fresh();
        $this->assertSame('percent', $fresh->discount_type);
        $this->assertSame(1250, $fresh->discount_value);
        $this->assertSame('2027-01-31 20:59:59', $fresh->discount_ends_at->utc()->toDateTimeString());
        $this->assertSame(43750, app(PaymentPackages::class)->price(Package::query()->find($fresh->package_id), $fresh)->minor);
        $this->assertSame(1250, AuditLog::query()->where('action', 'subscriber.updated')->sole()->new_values['discount_value']);

        $this->get(route('subscribers.show', $this->subscriber))->assertSee('12.5% off')->assertSee('until 31 Jan 2027');

        $this->put(route('subscribers.discount', $this->subscriber), ['discount_type' => 'fixed', 'discount_amount' => '5000'])
            ->assertSessionHas('success');
        $fresh = $this->fresh();
        $this->assertSame('fixed', $fresh->discount_type);
        $this->assertSame(5000, $fresh->discount_value);
        $this->assertNull($fresh->discount_ends_at);
        $this->get(route('subscribers.show', $this->subscriber))->assertSee('UGX 5,000 off');

        $this->delete(route('subscribers.discount.remove', $this->subscriber))->assertSessionHas('success');
        $fresh = $this->fresh();
        $this->assertNull($fresh->discount_type);
        $this->assertNull($fresh->discount_value);
    }

    public function test_invalid_discounts_are_rejected(): void
    {
        $this->actingAs($this->owner);

        foreach ([
            [['discount_type' => 'percent', 'discount_amount' => '101'], 'discount_amount'],
            [['discount_type' => 'percent', 'discount_amount' => '0'], 'discount_amount'],
            [['discount_type' => 'percent', 'discount_amount' => '1.234'], 'discount_amount'],
            [['discount_type' => 'fixed', 'discount_amount' => '10.5'], 'discount_amount'],
            [['discount_type' => 'fixed', 'discount_amount' => '-5'], 'discount_amount'],
            [['discount_type' => 'free', 'discount_amount' => '5'], 'discount_type'],
            [['discount_type' => 'percent', 'discount_amount' => '5', 'discount_ends_on' => '2027-01-09'], 'discount_ends_on'],
            [['discount_type' => 'percent', 'discount_amount' => ['5']], 'discount_amount'],
        ] as [$payload, $field]) {
            $this->from(route('subscribers.show', $this->subscriber))
                ->put(route('subscribers.discount', $this->subscriber), $payload)
                ->assertSessionHasErrors($field, errorBag: 'discount');
            $this->get(route('subscribers.show', $this->subscriber))->assertOk();
        }

        $this->assertNull($this->fresh()->discount_type);
    }

    public function test_discount_changes_need_confirmation_and_billing_permission(): void
    {
        $payload = ['discount_type' => 'percent', 'discount_amount' => '10'];

        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->put(route('subscribers.discount', $this->subscriber), $payload)
            ->assertRedirect(route('password.confirm'));
        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->delete(route('subscribers.discount.remove', $this->subscriber))
            ->assertRedirect(route('password.confirm'));
        $this->assertNull($this->fresh()->discount_type);

        foreach (['viewer', 'support'] as $role) {
            $this->actingAs($this->member($this->account, $role));
            $this->get(route('subscribers.show', $this->subscriber))->assertOk()->assertDontSee('Save discount');
            $this->put(route('subscribers.discount', $this->subscriber), $payload)->assertForbidden();
            $this->delete(route('subscribers.discount.remove', $this->subscriber))->assertForbidden();
        }

        $this->actingAs($this->member($this->account, 'finance'))
            ->put(route('subscribers.discount', $this->subscriber), $payload)
            ->assertSessionHas('success');
        $this->assertSame(1000, $this->fresh()->discount_value);
    }

    public function test_discounts_are_isolated_per_account(): void
    {
        $foreign = app(TenantContext::class)->runAs($this->account('Rival'), fn () => Subscriber::factory()->create());

        $this->actingAs($this->owner)
            ->put(route('subscribers.discount', $foreign), ['discount_type' => 'percent', 'discount_amount' => '50'])
            ->assertNotFound();
        $this->delete(route('subscribers.discount.remove', $foreign))->assertNotFound();

        $this->assertNull(app(TenantContext::class)->runAs($foreign->account_id, fn () => $foreign->fresh()->discount_type));
    }

    private function fresh(): Subscriber
    {
        $this->useTenant($this->account);

        return Subscriber::query()->findOrFail($this->subscriber->id);
    }
}
