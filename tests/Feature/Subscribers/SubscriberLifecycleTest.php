<?php

namespace Tests\Feature\Subscribers;

use App\Enums\SubscriberStatus;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class SubscriberLifecycleTest extends TestCase
{
    use CreatesSubscriberAccount, RefreshDatabase;

    private Account $account;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00:00', 'UTC'));
        $this->account = $this->account();
        $this->owner = $this->member($this->account);
    }

    public function test_staff_can_pause_until_a_date_and_resume(): void
    {
        $subscriber = $this->subscriber(['expires_at' => now()->addDays(10)]);

        $this->actingAs($this->owner)->get(route('subscribers.show', $subscriber))->assertOk()->assertSee('Pause until');

        $this->post(route('subscribers.pause', $subscriber), [])->assertSessionHasErrors('paused_until', errorBag: 'pause');
        $this->post(route('subscribers.pause', $subscriber), ['paused_until' => '2027-01-01T10:00'])
            ->assertSessionHasErrors('paused_until', errorBag: 'pause');

        $this->post(route('subscribers.pause', $subscriber), ['paused_until' => '2027-01-15T12:00'])
            ->assertRedirect(route('subscribers.show', $subscriber));

        $paused = $this->fresh($subscriber);
        $this->assertSame(SubscriberStatus::Paused, $paused->status);
        $this->assertSame('2027-01-15 09:00:00', $paused->paused_until->utc()->toDateTimeString());
        $this->get(route('subscribers.show', $subscriber))->assertSee('Resumes 15 Jan 2027, 12:00.');

        $this->post(route('subscribers.pause', $subscriber), ['indefinite' => '1'])->assertSessionHas('error');

        $this->travel(1)->days();
        $this->post(route('subscribers.resume', $subscriber))->assertSessionHas('success');

        $resumed = $this->fresh($subscriber);
        $this->assertSame(SubscriberStatus::Active, $resumed->status);
        $this->assertTrue($resumed->expires_at->equalTo(now()->addDays(10)));

        $this->post(route('subscribers.pause', $subscriber), ['indefinite' => '1'])->assertSessionHas('success');
        $this->assertNull($this->fresh($subscriber)->paused_until);
    }

    public function test_staff_can_block_with_a_reason_and_unblock(): void
    {
        $subscriber = $this->subscriber();

        $this->actingAs($this->owner)->post(route('subscribers.block', $subscriber), ['block_reason' => ' '])
            ->assertSessionHasErrors('block_reason', errorBag: 'block');

        $this->post(route('subscribers.block', $subscriber), ['block_reason' => 'Shared account'])->assertSessionHas('success');
        $this->assertSame(SubscriberStatus::Blocked, $this->fresh($subscriber)->status);
        $this->get(route('subscribers.show', $subscriber))->assertSee('Blocked: Shared account')->assertSee('Unblock');

        $this->post(route('subscribers.unblock', $subscriber))->assertSessionHas('success');
        $this->assertSame(SubscriberStatus::Active, $this->fresh($subscriber)->status);

        $this->post(route('subscribers.unblock', $subscriber))->assertSessionHas('error');
    }

    public function test_compensation_adds_time_and_needs_confirmation(): void
    {
        $subscriber = $this->subscriber(['expires_at' => now()->addDay()]);
        $payload = ['amount' => 2, 'unit' => 'hours', 'compensation_note' => 'Fibre cut'];

        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->post(route('subscribers.compensate', $subscriber), $payload)
            ->assertRedirect(route('password.confirm'));

        $this->actingAs($this->owner)->post(route('subscribers.compensate', $subscriber), ['amount' => 2, 'unit' => 'hours'])
            ->assertSessionHasErrors('compensation_note', errorBag: 'compensate');
        $this->post(route('subscribers.compensate', $subscriber), ['amount' => 400, 'unit' => 'days', 'compensation_note' => 'Too much'])
            ->assertSessionHasErrors('amount', errorBag: 'compensate');

        $this->post(route('subscribers.compensate', $subscriber), $payload)->assertSessionHas('success');
        $this->assertTrue($this->fresh($subscriber)->expires_at->equalTo(now()->addDay()->addHours(2)));
        $this->get(route('subscribers.show', $subscriber))->assertSee('Fibre cut')->assertSee('Compensation');

        $unlimited = $this->subscriber(['expires_at' => null]);
        $this->post(route('subscribers.compensate', $unlimited), $payload)->assertSessionHas('error');
    }

    public function test_delete_needs_confirmation_and_keeps_payments(): void
    {
        $subscriber = $this->subscriber();
        $payment = app(TenantContext::class)->runAs($this->account, fn () => Payment::factory()->confirmed()->create(['subscriber_id' => $subscriber->id]));

        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->delete(route('subscribers.destroy', $subscriber))
            ->assertRedirect(route('password.confirm'));

        $this->actingAs($this->owner)->delete(route('subscribers.destroy', $subscriber))->assertRedirect(route('subscribers.index'));
        $this->get(route('subscribers.show', $subscriber))->assertNotFound();

        $this->useTenant($this->account);
        $this->assertTrue(Subscriber::withTrashed()->find($subscriber->id)->trashed());
        $this->assertSame($subscriber->id, $payment->fresh()->subscriber_id);
        $this->assertSame($this->owner->id, AuditLog::query()->where('action', 'subscriber.deleted')->sole()->user_id);
    }

    public function test_lifecycle_routes_enforce_permissions(): void
    {
        $subscriber = $this->subscriber();

        $this->actingAs($this->member($this->account, 'viewer'));
        $this->get(route('subscribers.show', $subscriber))->assertOk()
            ->assertDontSee('Service actions')->assertDontSee('Add compensation')->assertDontSee('Delete subscriber');

        foreach (['pause', 'resume', 'block', 'unblock', 'binding', 'compensate'] as $action) {
            $this->post(route('subscribers.'.$action, $subscriber))->assertForbidden();
        }
        $this->delete(route('subscribers.destroy', $subscriber))->assertForbidden();

        $this->actingAs($this->member($this->account, 'support'));
        $this->get(route('subscribers.show', $subscriber))->assertSee('Service actions')
            ->assertDontSee('Add compensation')->assertDontSee('Delete subscriber');
        $this->post(route('subscribers.compensate', $subscriber), ['amount' => 1, 'unit' => 'days', 'compensation_note' => 'x'])->assertForbidden();
        $this->delete(route('subscribers.destroy', $subscriber))->assertForbidden();
        $this->post(route('subscribers.block', $subscriber), ['block_reason' => 'Abuse'])->assertSessionHas('success');
    }

    public function test_lifecycle_routes_are_isolated_per_account(): void
    {
        $foreign = $this->subscriber([], $this->account('Rival'));

        $this->actingAs($this->owner);
        foreach (['pause', 'resume', 'block', 'unblock', 'binding', 'compensate'] as $action) {
            $this->post(route('subscribers.'.$action, $foreign))->assertNotFound();
        }
        $this->delete(route('subscribers.destroy', $foreign))->assertNotFound();

        $this->assertSame(SubscriberStatus::Active, $this->fresh($foreign)->status);
    }

    public function test_related_links_appear_only_for_existing_routes_the_user_can_open(): void
    {
        $subscriber = $this->subscriber();
        $routes = Route::getRoutes();

        $this->actingAs($this->owner);
        $links = $this->get(route('subscribers.show', $subscriber))->viewData('links');
        foreach (['Payments' => 'payments.index', 'Sessions' => 'sessions.index', 'Messages' => 'messages.index'] as $label => $name) {
            $this->assertSame(Route::has($name), array_key_exists($label, $links));
        }

        foreach (['payments.index', 'sessions.index', 'messages.index'] as $name) {
            if (! Route::has($name)) {
                Route::get('/test-'.$name, fn () => 'ok')->name($name);
            }
        }
        $routes->refreshNameLookups();

        $links = $this->get(route('subscribers.show', $subscriber))->viewData('links');
        $expected = ['Payments', 'Sessions', 'Messages'];
        foreach (['Invoices' => 'invoices.index', 'Send message' => 'messages.compose', 'Tickets' => 'tickets.index', 'Equipment' => 'equipment.index'] as $label => $name) {
            if (Route::has($name)) {
                $expected[] = $label;
            }
        }
        $this->assertSame($expected, array_keys($links));
        $this->assertStringContainsString('subscriber_id='.$subscriber->id, $links['Payments']);

        $links = $this->actingAs($this->member($this->account, 'viewer'))->get(route('subscribers.show', $subscriber))->viewData('links');
        $expected = ['Sessions'];
        foreach (['Tickets' => 'tickets.index', 'Equipment' => 'equipment.index'] as $label => $name) {
            if (Route::has($name)) {
                $expected[] = $label;
            }
        }
        $this->assertSame($expected, array_keys($links));
    }

    private function subscriber(array $attributes = [], ?Account $account = null): Subscriber
    {
        return app(TenantContext::class)->runAs($account ?? $this->account, fn () => Subscriber::factory()->create($attributes));
    }

    private function fresh(Subscriber $subscriber): Subscriber
    {
        return app(TenantContext::class)->runAs($subscriber->account_id, fn () => Subscriber::query()->findOrFail($subscriber->id));
    }
}
