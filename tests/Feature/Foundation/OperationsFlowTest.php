<?php

namespace Tests\Feature\Foundation;

use App\Contracts\RouterClient;
use App\Contracts\RouterProvisioner;
use App\Enums\RouterMode;
use App\Models\Equipment;
use App\Models\Lead;
use App\Models\Message;
use App\Models\Payment;
use App\Models\RouterConnection;
use App\Models\Subscriber;
use App\Models\Ticket;
use App\Notifications\PlatformMailNotification;
use App\Services\Network\RouterConnectionMonitor;
use App\Services\Network\WireGuardRouterProvisioner;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Portal\BuildsPortal;
use Tests\TestCase;

class OperationsFlowTest extends TestCase
{
    use BuildsPortal, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    public function test_a_converted_lead_renews_on_the_portal_and_opens_a_ticket(): void
    {
        config(['payments.simulator.auto_settle' => true]);
        $owner = $this->member();
        $this->as($this->account, fn () => $this->package->update(['grace_minutes' => 120]));

        $this->actingAs($owner)->post(route('leads.store'), ['name' => 'Brian Okello', 'phone' => '0700765432'])->assertSessionHasNoErrors();
        $lead = Lead::query()->sole();
        $this->post(route('leads.convert', $lead), ['type' => 'pppoe', 'package_id' => $this->package->id])->assertSessionHasNoErrors();
        $subscriber = Subscriber::query()->findOrFail($lead->fresh()->subscriber_id);
        $this->assertFalse($subscriber->hasAccess());

        $this->put(route('subscribers.discount', $subscriber), ['discount_type' => 'percent', 'discount_amount' => '10'])->assertSessionHas('success');
        $equipment = Equipment::factory()->create();
        $this->post(route('equipment.assign', $equipment), ['account_number' => $subscriber->account_number])->assertSessionHasNoErrors();
        $this->get(route('subscribers.show', $subscriber))->assertOk()
            ->assertSee(route('tickets.index', ['subscriber_id' => $subscriber->id]))
            ->assertSee(route('equipment.index', ['subscriber_id' => $subscriber->id]));

        $other = $this->as($this->account, fn () => Ticket::factory()->create(['subscriber_id' => $this->subscriber->id]));

        $this->newBrowser();
        $this->signIn($subscriber);
        $this->post($this->url('renew.store'), ['payer_phone' => '0700765432'])->assertSessionHasNoErrors();

        $subscriber = $this->as($this->account, fn () => $subscriber->fresh());
        $this->assertTrue($subscriber->hasAccess());
        $this->assertTrue($subscriber->grace_until->equalTo($subscriber->expires_at->addMinutes(120)));
        $this->assertSame(45000, $this->as($this->account, fn () => Payment::query()->sole())->amount_minor);

        $this->post($this->url('tickets.store'), ['subject' => 'Slow internet', 'description' => 'Slow every evening', 'category' => 'speed'])
            ->assertSessionHasNoErrors();
        $ticket = $this->as($this->account, fn () => Ticket::query()->where('subscriber_id', $subscriber->id)->sole());
        $this->assertSame('portal', $ticket->source);
        $this->assertSame('speed', $ticket->category);
        $this->get($this->url('tickets.show', ['ticket' => $other->id]))->assertNotFound();

        $this->newBrowser();
        $this->actingAs($owner)->get(route('tickets.show', $ticket))->assertOk()->assertSee('Slow internet');
        $this->post(route('tickets.comments.store', $ticket), ['body' => 'We are checking', 'visibility' => 'public'])->assertSessionHas('success');
        $this->post(route('tickets.comments.store', $ticket), ['body' => 'Staff only note', 'visibility' => 'internal'])->assertSessionHas('success');

        $this->newBrowser();
        $this->signIn($subscriber);
        $this->get($this->url('tickets.show', ['ticket' => $ticket->id]))->assertOk()
            ->assertSee('We are checking')
            ->assertDontSee('Staff only note');
        $this->post($this->url('tickets.reply', ['ticket' => $ticket->id]), ['body' => 'Thanks'])->assertSessionHasNoErrors();
        $this->assertSame(3, $this->as($this->account, fn () => $ticket->comments()->count()));
    }

    public function test_a_router_outage_alerts_staff_and_compensation_keeps_grace(): void
    {
        Notification::fake();
        $owner = $this->member();
        $owner->update(['phone' => '+256700111222']);
        $router = $this->router();

        $this->actingAs($owner)->put(route('routers.alerts.update'), ['email' => [$owner->id], 'sms' => [$owner->id]])->assertSessionHas('success');

        $tenant = app(TenantContext::class);
        $tenant->set($this->account);
        $this->package->update(['grace_minutes' => 60]);
        $this->subscriber->update(['mikrotik_device_id' => $router->id]);

        /** @var WireGuardRouterProvisioner $provisioner */
        $provisioner = app(RouterProvisioner::class);
        preg_match('#/router-setup/([A-Za-z0-9]{48})#', $provisioner->issueSetupCommand($router, RouterMode::Managed), $match);
        $provisioner->redeemSetupToken($match[1]);
        $connection = app(RouterConnectionMonitor::class)->check(RouterConnection::query()->sole());

        app(RouterClient::class)->offline = true;
        app(RouterConnectionMonitor::class)->check($connection->fresh());

        Notification::assertSentOnDemandTimes(PlatformMailNotification::class, 1);
        $this->assertSame('router_offline', Message::query()->sole()->event);

        $review = $this->actingAs($owner)->post(route('routers.compensation.preview', $router), [
            'subscriber_ids' => [$this->subscriber->id], 'minutes' => 30, 'note' => 'Outage',
        ])->headers->get('Location');
        $this->post($review)->assertSessionHas('success');

        $subscriber = $this->subscriber->fresh();
        $this->assertTrue($subscriber->grace_until->equalTo($subscriber->expires_at->addMinutes(60)));
    }
}
