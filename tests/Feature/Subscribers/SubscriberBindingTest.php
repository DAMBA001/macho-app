<?php

namespace Tests\Feature\Subscribers;

use App\Contracts\RouterClient;
use App\Contracts\SubscriberService;
use App\Enums\RouterConnectionStatus;
use App\Enums\RouterMode;
use App\Enums\RouterOperationStatus;
use App\Enums\ServiceExtensionReason;
use App\Enums\SubscriberType;
use App\Events\SubscriberExpired;
use App\Jobs\Subscribers\SyncRouterBinding;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Models\RouterConnection;
use App\Models\RouterOperation;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Network\NetworkException;
use App\Services\Subscribers\BindingManager;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SubscriberBindingTest extends TestCase
{
    use CreatesSubscriberAccount, RefreshDatabase;

    private Account $account;

    private User $owner;

    private MikrotikDevice $router;

    private Package $package;

    private object $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = new class implements RouterClient
        {
            public array $rows = [];

            public array $commands = [];

            public bool $offline = false;

            private int $next = 1;

            public function execute(RouterConnection $connection, string $command, array $arguments = []): array
            {
                if ($this->offline) {
                    throw new NetworkException('The router could not be reached over the tunnel.');
                }

                $this->commands[] = [$command, $arguments];
                $router = $connection->mikrotik_device_id;
                $this->rows[$router] ??= [];

                switch ($command) {
                    case '/ip/hotspot/ip-binding/print':
                        return array_values(array_filter($this->rows[$router], function (array $row) use ($arguments) {
                            foreach ($arguments as $key => $value) {
                                if (($row[ltrim($key, '?')] ?? null) !== $value) {
                                    return false;
                                }
                            }

                            return true;
                        }));
                    case '/ip/hotspot/ip-binding/add':
                        $id = '*'.$this->next++;
                        $this->rows[$router][$id] = ['.id' => $id] + array_map(fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, $arguments);

                        return [['ret' => $id]];
                    case '/ip/hotspot/ip-binding/remove':
                        unset($this->rows[$router][$arguments['.id']]);

                        return [];
                    default:
                        return [];
                }
            }

            public function on(MikrotikDevice $router): array
            {
                return array_values($this->rows[$router->id] ?? []);
            }
        };
        $this->app->instance(RouterClient::class, $this->client);

        $this->account = $this->account();
        $this->owner = $this->member($this->account);
        $this->router = $this->managedRouter($this->account);
        $this->useTenant($this->account);
        $this->package = Package::factory()->hotspot()->create();
    }

    public function test_pppoe_static_ips_are_unique_per_router(): void
    {
        $this->useTenant(null);
        $form = ['type' => 'pppoe', 'name' => 'Ann', 'mikrotik_device_id' => $this->router->id, 'static_ip' => '10.0.0.5'];

        $this->actingAs($this->owner)->post(route('subscribers.store'), $form)->assertSessionHasNoErrors();
        $this->post(route('subscribers.store'), ['name' => 'Ben'] + $form)->assertSessionHasErrors('static_ip');
        $this->post(route('subscribers.store'), ['static_ip' => '2001:db8::1'] + $form)->assertSessionHasErrors('static_ip');

        $second = $this->router($this->account, 'Second');
        $this->post(route('subscribers.store'), ['name' => 'Ben', 'mikrotik_device_id' => $second->id] + $form)->assertSessionHasNoErrors();

        $this->useTenant($this->account);
        [$ann, $ben] = Subscriber::query()->orderBy('id')->get()->all();
        $this->useTenant(null);

        $this->get(route('subscribers.show', $ann))->assertSee('10.0.0.5');
        $this->get(route('subscribers.index', ['q' => '10.0.0.5']))->assertSee('Ann');

        $this->put(route('subscribers.update', $ben), ['type' => 'pppoe', 'name' => 'Ben', 'username' => $ben->username, 'mikrotik_device_id' => $this->router->id])
            ->assertSessionHasErrors('static_ip');

        $this->put(route('subscribers.update', $ann), ['type' => 'pppoe', 'name' => 'Ann B', 'username' => $ann->username, 'mikrotik_device_id' => $this->router->id])
            ->assertSessionHasNoErrors();
        $this->assertSame('10.0.0.5', $this->fresh($ann)->static_ip);

        $this->delete(route('subscribers.destroy', $ann));
        $this->put(route('subscribers.update', $ben), ['type' => 'pppoe', 'name' => 'Ben', 'username' => $ben->username, 'mikrotik_device_id' => $this->router->id])
            ->assertSessionHasNoErrors();

        $this->put(route('subscribers.update', $ben), ['type' => 'hotspot', 'name' => 'Ben', 'username' => $ben->username, 'mikrotik_device_id' => $this->router->id])
            ->assertSessionHasNoErrors();
        $this->assertNull($this->fresh($ben)->static_ip);
    }

    public function test_bindings_need_a_managed_router_and_an_address(): void
    {
        $unmanaged = $this->router($this->account, 'Plain');
        $readOnly = $this->managedRouter($this->account, 'Reader', RouterMode::ReadOnly);
        $this->useTenant(null);
        $this->actingAs($this->owner);

        $form = ['type' => 'binding', 'name' => 'Camera', 'mikrotik_device_id' => $this->router->id, 'mac_address' => 'aa-bb-cc-dd-ee-01'];

        $this->post(route('subscribers.store'), ['mikrotik_device_id' => $unmanaged->id] + $form)->assertSessionHasErrors('mikrotik_device_id');
        $this->post(route('subscribers.store'), ['mikrotik_device_id' => $readOnly->id] + $form)->assertSessionHasErrors('mikrotik_device_id');
        $this->post(route('subscribers.store'), ['mac_address' => ''] + $form)->assertSessionHasErrors('mac_address');
        $this->post(route('subscribers.store'), ['mac_address' => 'nope'] + $form)->assertSessionHasErrors('mac_address');

        $foreign = $this->managedRouter($this->account('Rival'), 'Foreign');
        $this->post(route('subscribers.store'), ['mikrotik_device_id' => $foreign->id] + $form)->assertSessionHasErrors('mikrotik_device_id');

        $this->post(route('subscribers.store'), $form + ['package_id' => $this->package->id, 'access_password' => 'ignored'])->assertSessionHasNoErrors();
        $this->post(route('subscribers.store'), ['name' => 'Copy'] + $form)->assertSessionHasErrors('mac_address');

        $this->useTenant($this->account);
        $subscriber = Subscriber::query()->sole();
        $this->assertSame('AA:BB:CC:DD:EE:01', $subscriber->mac_address);
        $this->assertNull($subscriber->access_password);
        $this->assertSame(0, RouterOperation::query()->count());
        $this->useTenant(null);

        $this->get(route('subscribers.show', $subscriber))->assertOk()->assertSee('Router binding')->assertDontSee('Credentials');
        $this->get(route('subscribers.edit', $subscriber))->assertOk()->assertSee('AA:BB:CC:DD:EE:01');
        $this->get(route('subscribers.index', ['type' => 'binding']))->assertSee('Camera');
    }

    public function test_bindings_follow_access_on_the_router(): void
    {
        $service = app(SubscriberService::class);
        $subscriber = $this->binding(['static_ip' => '10.10.0.9']);

        $this->assertSame([], $this->client->on($this->router));

        $service->renew($subscriber, $this->package, ServiceExtensionReason::Payment);
        $rows = $this->client->on($this->router);
        $this->assertCount(1, $rows);
        $this->assertSame('AA:BB:CC:DD:EE:01', $rows[0]['mac-address']);
        $this->assertSame('10.10.0.9', $rows[0]['to-address']);
        $this->assertSame('bypassed', $rows[0]['type']);

        $service->renew($subscriber, $this->package, ServiceExtensionReason::Payment);
        $this->assertSame(1, RouterOperation::query()->count());

        $service->pause($subscriber);
        $this->assertSame([], $this->client->on($this->router));
        $service->resume($subscriber);
        $this->assertCount(1, $this->client->on($this->router));

        $service->block($subscriber, 'Abuse');
        $this->assertSame([], $this->client->on($this->router));
        $service->unblock($subscriber);
        $this->assertCount(1, $this->client->on($this->router));

        $service->update($subscriber, ['static_ip' => null]);
        $this->assertArrayNotHasKey('to-address', $this->client->on($this->router)[0]);

        $second = $this->managedRouter($this->account, 'Second');
        $service->update($subscriber, ['mikrotik_device_id' => $second->id]);
        $this->assertSame([], $this->client->on($this->router));
        $this->assertCount(1, $this->client->on($second));

        $service->delete($subscriber);
        $this->assertSame([], $this->client->on($second));

        $this->assertSame(0, RouterOperation::query()->where('status', '!=', RouterOperationStatus::Succeeded->value)->count());
        $this->assertTrue(AuditLog::query()->where('action', 'subscriber.binding_synced')->exists());
    }

    public function test_operations_are_queued_on_the_network_queue(): void
    {
        Queue::fake();
        $subscriber = $this->binding(['expires_at' => now()->addDay()]);

        $operation = RouterOperation::query()->sole();
        $this->assertSame(BindingManager::PUSH, $operation->operation);
        $this->assertSame(RouterOperationStatus::Queued, $operation->status);
        $this->assertSame($subscriber->id, $operation->payload['subscriber_id']);

        Queue::assertPushedOn('network', SyncRouterBinding::class, fn (SyncRouterBinding $job) => $job->operationId === $operation->id);
    }

    public function test_expired_bindings_are_removed(): void
    {
        $first = $this->binding(['expires_at' => now()->addHour()]);
        $second = $this->binding(['mac_address' => 'AA:BB:CC:DD:EE:02', 'expires_at' => now()->addHour()]);
        $this->assertCount(2, $this->client->on($this->router));

        $this->travel(2)->hours();
        $this->useTenant(null);
        SubscriberExpired::dispatch($first);
        $this->assertCount(1, $this->client->on($this->router));

        $this->assertSame(1, app(BindingManager::class)->reconcileAll());
        $this->assertSame(0, app(BindingManager::class)->reconcileAll());
        $this->assertSame([], $this->client->on($this->router));

        $scheduled = collect(app(Schedule::class)->events())->pluck('description');
        $this->assertContains('subscribers:reconcile-bindings', $scheduled);
        $this->assertSame(SubscriberType::Binding, $this->fresh($second)->type);
    }

    public function test_failed_operations_can_be_retried_from_the_page(): void
    {
        $this->client->offline = true;
        $subscriber = $this->binding(['expires_at' => now()->addDay()]);

        $operation = RouterOperation::query()->sole();
        $this->assertSame(RouterOperationStatus::Failed, $operation->status);
        $this->assertSame('The router could not be reached over the tunnel.', $operation->error);
        $this->assertSame(0, app(BindingManager::class)->reconcileAll());

        $this->client->offline = false;
        $this->useTenant(null);
        $this->actingAs($this->owner)->get(route('subscribers.show', $subscriber))->assertSee('Retry binding update');
        $this->post(route('subscribers.binding', $subscriber))->assertSessionHas('success');

        $this->assertCount(1, $this->client->on($this->router));
    }

    public function test_existing_foreign_bindings_are_not_overwritten(): void
    {
        $this->client->rows[$this->router->id]['*99'] = ['.id' => '*99', 'mac-address' => 'AA:BB:CC:DD:EE:01', 'type' => 'blocked'];

        $this->binding(['expires_at' => now()->addDay()]);

        $this->assertSame(RouterOperationStatus::Failed, RouterOperation::query()->sole()->status);
        $this->assertCount(1, $this->client->on($this->router));
    }

    public function test_leaving_the_binding_type_removes_it_and_adds_a_password(): void
    {
        $subscriber = $this->binding(['expires_at' => now()->addDay()]);

        app(SubscriberService::class)->update($subscriber, ['type' => 'hotspot']);

        $this->assertSame([], $this->client->on($this->router));
        $this->assertNotNull($subscriber->fresh()->access_password);
    }

    public function test_a_binding_can_still_be_renamed_after_its_router_turns_read_only(): void
    {
        $subscriber = $this->binding(['expires_at' => now()->addDay()]);
        RouterConnection::query()->where('mikrotik_device_id', $this->router->id)->update(['mode' => RouterMode::ReadOnly->value]);
        $service = app(SubscriberService::class);

        $service->update($subscriber, ['name' => 'Renamed']);
        $this->assertSame('Renamed', $subscriber->fresh()->name);

        $service->pause($subscriber);
        $this->assertSame(RouterOperationStatus::Failed, RouterOperation::query()->latest('id')->first()->status);

        $this->expectException(ValidationException::class);
        $service->update($subscriber, ['mac_address' => 'AA:BB:CC:DD:EE:09']);
    }

    private function binding(array $attributes = []): Subscriber
    {
        return app(SubscriberService::class)->create($attributes + [
            'type' => 'binding',
            'name' => 'Camera',
            'mikrotik_device_id' => $this->router->id,
            'package_id' => $this->package->id,
            'mac_address' => 'AA:BB:CC:DD:EE:01',
        ]);
    }

    private function managedRouter(Account $account, string $name = 'Main Router', RouterMode $mode = RouterMode::Managed): MikrotikDevice
    {
        $router = $this->router($account, $name);

        app(TenantContext::class)->runAs($account, fn () => RouterConnection::query()->create([
            'account_id' => $account->id,
            'mikrotik_device_id' => $router->id,
            'mode' => $mode,
            'status' => RouterConnectionStatus::Online,
            'tunnel_ip' => '10.200.'.intdiv($router->id, 250).'.'.($router->id % 250 + 2),
            'api_username' => 'macho',
            'api_password' => 'router-secret',
        ]));

        return $router;
    }

    private function fresh(Subscriber $subscriber): Subscriber
    {
        return app(TenantContext::class)->runAs($subscriber->account_id, fn () => Subscriber::query()->findOrFail($subscriber->id));
    }
}
