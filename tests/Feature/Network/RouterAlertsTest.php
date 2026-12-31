<?php

namespace Tests\Feature\Network;

use App\Enums\RouterConnectionStatus;
use App\Jobs\Network\CheckRouterConnection;
use App\Models\AuditLog;
use App\Models\Message;
use App\Models\RouterConnection;
use App\Models\RouterStatusEvent;
use App\Notifications\PlatformMailNotification;
use App\Services\Network\RouterConnectionMonitor;
use App\Services\Network\RouterStatusHistory;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RouterAlertsTest extends TestCase
{
    use BuildsRouters, RefreshDatabase;

    public function test_outage_and_recovery_alert_chosen_staff(): void
    {
        Notification::fake();
        [$owner, $account, , $router] = $this->isp();
        $owner->update(['phone' => '0700123456']);
        $technician = $this->staff($account, 'technician');
        $account->forceFill(['settings' => ['invoice_prefix' => 'INV']])->save();

        $this->actingAs($owner)->get(route('routers.alerts'))->assertOk()->assertSee('+256700123456');
        $this->put(route('routers.alerts.update'), ['email' => [$owner->id, $technician->id], 'sms' => [$owner->id]])->assertSessionHas('success');

        $account->refresh();
        $this->assertSame('INV', $account->setting('invoice_prefix'));
        $this->assertCount(2, $account->setting('network.alert_recipients'));

        $this->tenant($account);
        $connection = $this->connect($router);
        Notification::assertNothingSent();
        $this->assertSame(0, Message::query()->count());

        $this->toggle($connection, offline: true);
        Notification::assertSentOnDemandTimes(PlatformMailNotification::class, 2);
        $sms = Message::query()->sole();
        $this->assertSame('+256700123456', $sms->recipient);
        $this->assertSame('router_offline', $sms->event);

        $this->travel(3)->minutes();
        $this->toggle($connection, offline: false);
        Notification::assertSentOnDemandTimes(PlatformMailNotification::class, 4);
        $recovery = Message::query()->latest('id')->first();
        $this->assertSame('router_online', $recovery->event);
        $this->assertStringContainsString('down for 3m', $recovery->body);

        $this->assertSame(['online', 'offline', 'online'], RouterStatusEvent::query()->orderBy('id')->get()->map(fn ($e) => $e->status->value)->all());
        $this->assertTrue(AuditLog::query()->where('action', 'router.alerts_updated')->exists());

        $this->actingAs($owner)->get(route('routers.show', $router))->assertOk()->assertSee('Availability history')->assertSee('Sent (2 email, 1 SMS)');
    }

    public function test_first_online_after_a_new_setup_is_ignored(): void
    {
        Notification::fake();
        [$owner, $account, , $router] = $this->isp();
        $this->actingAs($owner)->put(route('routers.alerts.update'), ['email' => [$owner->id]]);
        $this->tenant($account);

        $connection = $this->connect($router);
        $this->toggle($connection, offline: true);
        Notification::assertSentOnDemandTimes(PlatformMailNotification::class, 1);

        $this->client()->offline = false;
        $this->connect($router);
        Notification::assertSentOnDemandTimes(PlatformMailNotification::class, 1);
    }

    public function test_flapping_does_not_repeat_alerts(): void
    {
        Notification::fake();
        [$owner, $account, , $router] = $this->isp();
        $this->actingAs($owner)->put(route('routers.alerts.update'), ['email' => [$owner->id]]);
        $this->tenant($account);
        $connection = $this->connect($router);

        $this->toggle($connection, true);
        $this->toggle($connection, false);
        $this->toggle($connection, true);
        $this->toggle($connection, false);
        $this->toggle($connection, true);

        Notification::assertSentOnDemandTimes(PlatformMailNotification::class, 2);
        $this->assertSame(RouterStatusEvent::ALERT_SUPPRESSED, RouterStatusEvent::query()->latest('id')->first()->alert_status);

        CheckRouterConnection::dispatch($account->id, $connection->id);
        Notification::assertSentOnDemandTimes(PlatformMailNotification::class, 2);

        $this->travel(16)->minutes();
        CheckRouterConnection::dispatch($account->id, $connection->id);
        Notification::assertSentOnDemandTimes(PlatformMailNotification::class, 3);

        $this->tenant($account);
        $this->toggle($connection, false);
        Notification::assertSentOnDemandTimes(PlatformMailNotification::class, 4);
    }

    public function test_inactive_staff_stop_receiving_alerts(): void
    {
        Notification::fake();
        [$owner, $account, , $router] = $this->isp();
        $technician = $this->staff($account, 'technician');
        $this->actingAs($owner)->put(route('routers.alerts.update'), ['email' => [$technician->id]]);
        $technician->forceFill(['is_active' => false])->save();

        $this->tenant($account);
        $this->toggle($this->connect($router), true);
        Notification::assertNothingSent();
        $this->assertSame(2, RouterStatusEvent::query()->count());
    }

    public function test_recipients_are_validated_and_guarded(): void
    {
        [$owner, $account] = $this->isp();
        [$foreignOwner] = $this->isp('Other');
        $inactive = $this->staff($account, 'technician');
        $inactive->forceFill(['is_active' => false])->save();

        $this->actingAs($this->staff($account, 'technician'))->get(route('routers.alerts'))->assertForbidden();
        $this->put(route('routers.alerts.update'), ['email' => [$owner->id]])->assertForbidden();

        $this->actingAs($owner);
        $this->put(route('routers.alerts.update'), ['email' => [$foreignOwner->id]])->assertSessionHasErrors('email.0');
        $this->put(route('routers.alerts.update'), ['email' => [$inactive->id]])->assertSessionHasErrors('recipients');
        $this->put(route('routers.alerts.update'), ['sms' => [$owner->id]])->assertSessionHasErrors('recipients');
        $this->assertNull($account->fresh()->setting('network.alert_recipients'));
    }

    public function test_alerts_and_history_stay_within_their_account(): void
    {
        Notification::fake();
        [$owner, $account, , $router] = $this->isp();
        [, $other, , $foreign] = $this->isp('Other');
        $this->actingAs($owner)->put(route('routers.alerts.update'), ['email' => [$owner->id]]);
        $other->forceFill(['settings' => ['network' => ['alert_recipients' => [['user_id' => $owner->id, 'email' => true]]]]])->save();

        $this->tenant($other);
        $this->toggle($this->connect($foreign), true);
        Notification::assertNothingSent();

        $this->tenant($account);
        $this->assertSame(0, RouterStatusEvent::query()->count());
        $this->actingAs($owner)->get(route('routers.show', $router))->assertSee('No availability changes recorded yet.');
    }

    public function test_old_history_is_pruned_but_the_latest_is_kept(): void
    {
        [, $account, , $router] = $this->isp();
        $this->tenant($account);
        $connection = $this->connect($router);
        $this->toggle($connection, true);
        $this->travel(200)->days();

        $this->assertSame(1, RouterStatusHistory::prune(app(TenantContext::class)));
        $this->assertSame(RouterConnectionStatus::Offline, RouterStatusEvent::query()->sole()->status);
    }

    private function toggle(RouterConnection $connection, bool $offline): void
    {
        $this->client()->offline = $offline;
        app(RouterConnectionMonitor::class)->check($connection->fresh());
    }
}
