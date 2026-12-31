<?php

namespace Tests\Feature\Subscribers;

use App\Enums\SubscriberStatus;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Package;
use App\Models\Subscriber;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriberPagesTest extends TestCase
{
    use CreatesSubscriberAccount, RefreshDatabase;

    private Account $account;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = $this->account();
        $this->owner = $this->member($this->account);
    }

    public function test_archived_packages_stay_available_to_existing_subscribers(): void
    {
        $package = $this->package(['name' => 'Legacy Plan']);
        $subscriber = $this->subscriber(['package_id' => $package->id]);
        $tenant = app(TenantContext::class);
        $payment = $tenant->runAs($this->account, fn () => \App\Models\Payment::factory()->create(['package_id' => $package->id]));
        $invoice = $tenant->runAs($this->account, fn () => \App\Models\Invoice::factory()->create(['package_id' => $package->id]));

        $this->actingAs($this->owner)->delete(route('packages.destroy', $package))->assertRedirect();

        $this->get(route('subscribers.index'))->assertOk()->assertSee('Legacy Plan (archived)');
        $this->get(route('subscribers.show', $subscriber))->assertOk()->assertSee('Legacy Plan (archived)');
        $this->get(route('subscribers.edit', $subscriber))->assertOk()
            ->assertViewHas('packageOptions', fn (array $options) => $options[0]['id'] === (string) $package->id);

        $this->put(route('subscribers.update', $subscriber), [
            'type' => 'pppoe', 'name' => 'Renamed', 'username' => $subscriber->username, 'package_id' => $package->id,
        ])->assertSessionHasNoErrors();

        $tenant->runAs($this->account, function () use ($subscriber, $package, $payment, $invoice) {
            $fresh = $subscriber->fresh();
            $this->assertSame($package->id, $fresh->package->id);
            $this->assertSame($package->id, $payment->fresh()->package->id);
            $this->assertSame($package->id, $invoice->fresh()->package->id);

            $extension = app(\App\Contracts\SubscriberService::class)
                ->renew($fresh, $fresh->package, \App\Enums\ServiceExtensionReason::Manual);
            $this->assertSame($package->id, $extension->fresh()->package->id);
        });
    }

    private function subscriber(array $attributes = [], ?Account $account = null): Subscriber
    {
        return app(TenantContext::class)->runAs($account ?? $this->account, fn () => Subscriber::factory()->create($attributes));
    }

    private function package(array $attributes = [], ?Account $account = null): Package
    {
        return app(TenantContext::class)->runAs($account ?? $this->account, fn () => Package::factory()->create($attributes));
    }

    private function fresh(Subscriber $subscriber): Subscriber
    {
        return app(TenantContext::class)->runAs($subscriber->account_id, fn () => Subscriber::query()->findOrFail($subscriber->id));
    }

    public function test_owner_can_create_view_and_edit_a_subscriber(): void
    {
        $router = $this->router($this->account);
        $package = $this->package(['name' => 'Home Fibre']);

        $this->actingAs($this->owner)->get(route('subscribers.create'))->assertOk()->assertSee('Home Fibre');

        $response = $this->post(route('subscribers.store'), [
            'type' => 'pppoe',
            'name' => 'Grace Nakato',
            'username' => 'grace',
            'access_password' => 'pass1234',
            'phone' => '0772123456',
            'email' => 'grace@example.com',
            'address' => 'Ntinda',
            'package_id' => $package->id,
            'mikrotik_device_id' => $router->id,
        ]);

        $this->useTenant($this->account);
        $subscriber = Subscriber::query()->sole();
        $this->useTenant(null);

        $response->assertRedirect(route('subscribers.show', $subscriber));
        $this->assertSame('+256772123456', $subscriber->phone);

        $this->get(route('subscribers.show', $subscriber))->assertOk()->assertSee('Grace Nakato')->assertSee('pass1234');
        $this->get(route('subscribers.edit', $subscriber))->assertOk();

        $this->put(route('subscribers.update', $subscriber), [
            'type' => 'pppoe',
            'name' => 'Grace N.',
            'username' => 'grace',
            'access_password' => '',
            'package_id' => $package->id,
            'mikrotik_device_id' => $router->id,
        ])->assertRedirect(route('subscribers.show', $subscriber));

        $updated = $this->fresh($subscriber);
        $this->assertSame('Grace N.', $updated->name);
        $this->assertSame('pass1234', $updated->access_password);
        $this->assertNull($updated->phone);
    }

    public function test_hotspot_subscribers_can_be_created_and_bindings_need_a_router(): void
    {
        $hotspot = app(TenantContext::class)->runAs($this->account, fn () => Package::factory()->hotspot()->create());

        $this->actingAs($this->owner)
            ->post(route('subscribers.store'), ['type' => 'hotspot', 'name' => 'Cafe', 'package_id' => $hotspot->id])
            ->assertSessionHasNoErrors();

        $this->post(route('subscribers.store'), ['type' => 'binding', 'name' => 'Camera'])
            ->assertSessionHasErrors('mikrotik_device_id');
    }

    public function test_form_validation_errors_are_shown_without_keeping_the_password(): void
    {
        $deleted = $this->subscriber(['username' => 'taken']);
        app(TenantContext::class)->runAs($this->account, fn () => $deleted->delete());
        $hotspot = app(TenantContext::class)->runAs($this->account, fn () => Package::factory()->hotspot()->create());

        $this->actingAs($this->owner)
            ->post(route('subscribers.store'), ['type' => 'pppoe', 'name' => 'A', 'username' => 'taken', 'access_password' => 'hidden-pass'])
            ->assertSessionHasErrors('username')
            ->assertSessionMissing('_old_input.access_password');

        $this->post(route('subscribers.store'), ['type' => 'pppoe', 'name' => 'A', 'phone' => 'abc'])
            ->assertSessionHasErrors('phone');

        $this->post(route('subscribers.store'), ['type' => 'pppoe', 'name' => 'A', 'package_id' => $hotspot->id])
            ->assertSessionHasErrors('package_id');
    }

    public function test_list_filters_searches_and_paginates(): void
    {
        config(['subscribers.per_page' => 2]);
        $router = $this->router($this->account);
        $package = $this->package(['name' => 'Business']);

        $this->subscriber(['name' => 'Alpha One', 'package_id' => $package->id, 'mikrotik_device_id' => $router->id, 'phone' => '+256700111222']);
        $this->subscriber(['name' => 'Bravo Two', 'status' => SubscriberStatus::Paused]);
        app(TenantContext::class)->runAs($this->account, fn () => Subscriber::factory()->hotspot()->create(['name' => 'Charlie Three']));

        $this->actingAs($this->owner)->get(route('subscribers.index'))
            ->assertOk()->assertSee('Charlie Three')->assertSee('Bravo Two')->assertDontSee('Alpha One');
        $this->get(route('subscribers.index', ['page' => 2]))->assertSee('Alpha One');

        $this->get(route('subscribers.index', ['type' => 'hotspot']))->assertSee('Charlie Three')->assertDontSee('Bravo Two');
        $this->get(route('subscribers.index', ['status' => 'paused']))->assertSee('Bravo Two')->assertDontSee('Charlie Three');
        $this->get(route('subscribers.index', ['package_id' => $package->id]))->assertSee('Alpha One')->assertDontSee('Bravo Two');
        $this->get(route('subscribers.index', ['mikrotik_device_id' => $router->id]))->assertSee('Alpha One')->assertDontSee('Bravo Two');
        $this->get(route('subscribers.index', ['q' => 'bRaVo']))->assertSee('Bravo Two')->assertDontSee('Charlie Three');
        $this->get(route('subscribers.index', ['q' => '0700 111 222']))->assertSee('Alpha One')->assertDontSee('Bravo Two');
        $this->get(route('subscribers.index', ['q' => '%']))->assertSee('No matching subscribers');
    }

    public function test_expiry_change_requires_a_reason_and_uses_the_account_timezone(): void
    {
        $subscriber = $this->subscriber();

        $this->actingAs($this->owner)
            ->post(route('subscribers.expiry', $subscriber), ['expires_at' => '2030-01-01T12:00'])
            ->assertSessionHasErrors('note');

        $this->post(route('subscribers.expiry', $subscriber), ['expires_at' => '2030-01-01T12:00', 'note' => 'Promised payment'])
            ->assertRedirect(route('subscribers.show', $subscriber));

        $this->assertSame('2030-01-01 09:00:00', $this->fresh($subscriber)->expires_at->utc()->toDateTimeString());
        $this->get(route('subscribers.show', $subscriber))->assertSee('Promised payment')->assertSee('1 Jan 2030, 12:00');

        $this->useTenant($this->account);
        $this->assertSame($this->owner->id, AuditLog::query()->where('action', 'subscriber.expiry_changed')->sole()->user_id);
        $this->useTenant(null);

        $this->post(route('subscribers.expiry', $subscriber), ['no_expiry' => '1', 'note' => 'Office line'])->assertSessionHasNoErrors();
        $this->assertNull($this->fresh($subscriber)->expires_at);
    }

    public function test_expiry_change_needs_password_confirmation(): void
    {
        $subscriber = $this->subscriber();

        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->post(route('subscribers.expiry', $subscriber), ['expires_at' => '2030-01-01T12:00', 'note' => 'x'])
            ->assertRedirect(route('password.confirm'));
    }

    public function test_routes_enforce_permissions(): void
    {
        $subscriber = $this->subscriber();
        $viewer = $this->member($this->account, 'viewer');

        $this->actingAs($this->member($this->account, 'mystery'));
        $this->get(route('subscribers.index'))->assertForbidden();
        $this->get(route('subscribers.show', $subscriber))->assertForbidden();

        $this->actingAs($viewer);
        $this->get(route('subscribers.index'))->assertOk()->assertDontSee('Add subscriber');
        $this->get(route('subscribers.create'))->assertForbidden();
        $this->post(route('subscribers.store'), ['type' => 'pppoe', 'name' => 'X'])->assertForbidden();
        $this->get(route('subscribers.edit', $subscriber))->assertForbidden();
        $this->put(route('subscribers.update', $subscriber), ['type' => 'pppoe', 'name' => 'X', 'username' => 'x'])->assertForbidden();
        $this->post(route('subscribers.expiry', $subscriber), ['no_expiry' => 1, 'note' => 'x'])->assertForbidden();

        $this->actingAs($this->member($this->account, 'support'));
        $this->post(route('subscribers.expiry', $subscriber), ['no_expiry' => 1, 'note' => 'x'])->assertForbidden();
    }

    public function test_credentials_are_hidden_without_permission(): void
    {
        $subscriber = $this->subscriber(['access_password' => 'very-private']);
        $finance = $this->member($this->account, 'finance');

        $this->actingAs($finance)->get(route('subscribers.show', $subscriber))
            ->assertOk()->assertDontSee('very-private')->assertDontSee('Credentials');
        $this->get(route('subscribers.edit', $subscriber))->assertOk()->assertDontSee('name="access_password"', false);

        $this->put(route('subscribers.update', $subscriber), [
            'type' => 'pppoe',
            'name' => $subscriber->name,
            'username' => $subscriber->username,
            'package_id' => $subscriber->package_id,
            'access_password' => 'takeover',
        ])->assertSessionHasNoErrors();

        $this->assertSame('very-private', $this->fresh($subscriber)->access_password);
    }

    public function test_other_accounts_are_isolated(): void
    {
        $other = $this->account('Rival');
        $foreign = $this->subscriber(['name' => 'Foreign Customer'], $other);
        $foreignPackage = $this->package(['name' => 'Foreign Plan'], $other);
        $foreignRouter = $this->router($other, 'Foreign Router');

        $this->actingAs($this->owner);
        $this->get(route('subscribers.index'))->assertOk()->assertDontSee('Foreign Customer')->assertDontSee('Foreign Plan')->assertDontSee('Foreign Router');
        $this->get(route('subscribers.create'))->assertOk()->assertDontSee('Foreign Plan')->assertDontSee('Foreign Router');
        $this->get(route('subscribers.show', $foreign))->assertNotFound();
        $this->get(route('subscribers.edit', $foreign))->assertNotFound();
        $this->put(route('subscribers.update', $foreign), ['type' => 'pppoe', 'name' => 'X', 'username' => 'x'])->assertNotFound();
        $this->post(route('subscribers.expiry', $foreign), ['no_expiry' => 1, 'note' => 'x'])->assertNotFound();

        $this->post(route('subscribers.store'), [
            'type' => 'pppoe',
            'name' => 'Mine',
            'package_id' => $foreignPackage->id,
            'mikrotik_device_id' => $foreignRouter->id,
            'site_id' => $foreignRouter->site_id,
        ])->assertSessionHasErrors(['package_id', 'mikrotik_device_id', 'site_id']);

        $this->get(route('subscribers.index', ['package_id' => $foreignPackage->id]))->assertSessionHasErrors('package_id');
    }
}
