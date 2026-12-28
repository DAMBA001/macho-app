<?php

namespace Tests\Feature\Network;

use App\Contracts\SubscriberService;
use App\Enums\ServiceExtensionReason;
use App\Enums\SubscriberStatus;
use App\Models\AuditLog;
use App\Models\RouterOperation;
use App\Models\ServiceExtension;
use App\Models\Subscriber;
use App\Services\Network\OutageCompensation;
use App\Services\Subscribers\SubscriberActionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class OutageCompensationTest extends TestCase
{
    use BuildsRouters, RefreshDatabase;

    public function test_preview_then_apply_once(): void
    {
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $this->freezeSecond();
        $alice = Subscriber::factory()->create(['account_id' => $account->id, 'mikrotik_device_id' => $router->id, 'name' => 'Alice']);
        $bob = Subscriber::factory()->create(['account_id' => $account->id, 'mikrotik_device_id' => $router->id, 'name' => 'Bob']);
        $blocked = Subscriber::factory()->create(['account_id' => $account->id, 'mikrotik_device_id' => $router->id, 'name' => 'Carol', 'status' => SubscriberStatus::Blocked]);
        $before = $alice->expires_at;

        $this->actingAs($owner)->get(route('routers.compensation.create', $router))->assertOk()->assertSee('Alice')->assertSee('Blocked');
        $this->get(route('routers.compensation.create', [$router, 'q' => 'ali']))->assertSee('Alice')->assertDontSee('Bob');

        $response = $this->post(route('routers.compensation.preview', $router), [
            'subscriber_ids' => [$alice->id, $blocked->id],
            'minutes' => 90,
            'note' => 'Fibre cut',
        ])->assertRedirect();
        $review = $response->headers->get('Location');

        $this->get($review)->assertOk()->assertSee('Alice')->assertSee('Skipped subscribers')->assertDontSee('Bob');
        $this->tenant($account);
        $this->assertSame(0, ServiceExtension::query()->count());

        $this->withoutPasswordConfirmation()->from($review)->post($review)->assertRedirect(route('password.confirm'));

        $this->actingAs($owner)->post($review)->assertSessionHas('success');
        $this->post($review)->assertSessionHas('error', 'This compensation run was already applied.');

        $this->tenant($account);
        $extension = ServiceExtension::query()->sole();
        $this->assertSame(ServiceExtensionReason::Compensation, $extension->reason);
        $this->assertSame($alice->id, $extension->subscriber_id);
        $this->assertTrue($alice->fresh()->expires_at->equalTo($before->addMinutes(90)));
        $this->assertTrue($bob->fresh()->expires_at->equalTo($bob->expires_at));

        $run = RouterOperation::query()->sole();
        $this->get(route('routers.compensation.show', [$router, $run->id]))->assertOk()->assertSee('Alice')->assertSee('Compensated');
        $this->tenant($account);
        $this->assertTrue(AuditLog::query()->where('action', 'router.compensation_applied')->exists());

        app(OutageCompensation::class)->apply($router, $run->payload['token'], [$alice->id], 90, 'Fibre cut');
        $this->assertSame(1, ServiceExtension::query()->count());
    }

    public function test_failures_are_recorded_per_subscriber(): void
    {
        [$owner, $account, , $router] = $this->isp();
        $this->tenant($account);
        $subscriber = Subscriber::factory()->create(['account_id' => $account->id, 'mikrotik_device_id' => $router->id]);

        $service = Mockery::mock(SubscriberService::class);
        $service->shouldReceive('compensate')->once()->andThrow(new SubscriberActionException('Not today.'));
        $this->app->instance(SubscriberService::class, $service);

        $review = $this->actingAs($owner)->post(route('routers.compensation.preview', $router), [
            'subscriber_ids' => [$subscriber->id], 'minutes' => 10, 'note' => 'Outage',
        ])->headers->get('Location');

        $this->post($review)->assertSessionHas('error', 'No subscriber could be compensated.');
        $this->tenant($account);
        $run = RouterOperation::query()->sole();
        $this->assertSame('Not today.', $run->result['skipped'][$subscriber->id]);
    }

    public function test_only_subscribers_of_this_router_and_account_are_accepted(): void
    {
        [$owner, $account, $site, $router] = $this->isp();
        [, $other, , $foreignRouter] = $this->isp('Other');
        $this->tenant($other);
        $foreign = Subscriber::factory()->create(['account_id' => $other->id, 'mikrotik_device_id' => $foreignRouter->id]);
        $this->tenant($account);
        $elsewhere = Subscriber::factory()->create(['account_id' => $account->id, 'mikrotik_device_id' => $this->router($site, 'Second')->id]);

        $this->actingAs($owner);
        foreach ([$foreign->id, $elsewhere->id] as $id) {
            $this->post(route('routers.compensation.preview', $router), ['subscriber_ids' => [$id], 'minutes' => 10, 'note' => 'x'])
                ->assertSessionHasErrors('subscriber_ids');
        }

        $this->get(route('routers.compensation.create', $foreignRouter->id))->assertNotFound();
        $this->post(route('routers.compensation.preview', $foreignRouter->id))->assertNotFound();
        $this->post(route('routers.compensation.apply', [$foreignRouter->id, 'abc']))->assertNotFound();
        $this->get(route('routers.compensation.show', [$foreignRouter->id, 1]))->assertNotFound();

        $this->post(route('routers.compensation.apply', [$router, 'unknown']))->assertSessionHas('error');
    }

    public function test_compensation_needs_change_expiry(): void
    {
        [, $account, , $router] = $this->isp();

        $this->actingAs($this->staff($account, 'technician'))->get(route('routers.show', $router))->assertDontSee('Outage compensation');
        $this->get(route('routers.compensation.create', $router))->assertForbidden();
        $this->post(route('routers.compensation.preview', $router))->assertForbidden();
        $this->get(route('routers.compensation.review', [$router, 'abc']))->assertForbidden();
        $this->post(route('routers.compensation.apply', [$router, 'abc']))->assertForbidden();
        $this->get(route('routers.compensation.show', [$router, 1]))->assertForbidden();
    }
}
