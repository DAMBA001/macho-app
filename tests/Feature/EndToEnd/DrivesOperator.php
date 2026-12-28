<?php

namespace Tests\Feature\EndToEnd;

use App\Enums\RouterConnectionStatus;
use App\Models\Account;
use App\Models\Integration;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Models\Payment;
use App\Models\RouterConnection;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Payments\Gateways\SimulatorGateway;
use App\Tenancy\TenantContext;
use Closure;
use Database\Seeders\PlanSeeder;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Portal\BuildsPortal;
use Tests\Feature\Radius\BuildsRadius;

/**
 * Drives the console, the payment simulator and the RADIUS bridge over HTTP
 * the way a newly registered operator, a gateway and FreeRADIUS would.
 */
trait DrivesOperator
{
    use BuildsPortal, BuildsRadius {
        BuildsRadius::router insteadof BuildsPortal;
    }

    protected const PASSWORD = 'operator-password';

    protected const BRIDGE_SECRET = 'bridge-secret-for-end-to-end-0123456789';

    protected User $owner;

    protected MikrotikDevice $device;

    protected function setUpOperator(): void
    {
        Http::preventStrayRequests();
        Notification::fake();
        $this->seed(PlanSeeder::class);
        $this->travelTo(now()->startOfMinute());

        config([
            'radius.bridge.secret' => self::BRIDGE_SECRET,
            'radius.bridge.allowed_ips' => [],
            'payments.simulator.auto_settle' => false,
            'messaging.africastalking.api_key' => null,
            'hotspot.portal_url' => 'https://wifi.example.com',
            'portal.url' => 'https://portal.example.com',
            'portal.enabled_by_default' => true,
        ]);

        foreach (['client_id', 'client_secret', 'wallet_id', 'callback_secret'] as $field) {
            config(['payments.iotec.'.$field => null]);
        }
    }

    /**
     * Start every request without a tenant left over from the previous one,
     * as a fresh PHP process would.
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        app(TenantContext::class)->set(null);

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    protected function registerOperator(string $company = 'Nile Net'): void
    {
        $this->leaveConsole();
        $email = Str::slug($company).'@example.com';

        $this->get('/register')->assertOk();
        $this->post('/register', [
            'name' => 'Owner of '.$company,
            'company_name' => $company,
            'country_code' => 'UG',
            'email' => $email,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertSessionHasNoErrors()->assertRedirect(route('dashboard', absolute: false));

        $this->owner = User::query()->where('email', $email)->sole();
        $this->account = Account::query()->findOrFail($this->owner->account_id);
        $this->assertAuthenticatedAs($this->owner);
        $this->assertFalse($this->owner->hasVerifiedEmail());

        $this->get(route('dashboard'))->assertRedirect(route('verification.notice'));

        $link = null;
        Notification::assertSentTo($this->owner, VerifyEmail::class, function (VerifyEmail $notification) use (&$link) {
            $link = $notification->toMail($this->owner)->actionUrl;

            return true;
        });

        $this->get($link)->assertRedirect(route('dashboard', absolute: false));
        $this->assertTrue($this->owner->fresh()->hasVerifiedEmail());
        $this->get(route('dashboard'))->assertOk();
    }

    protected function createPackage(array $overrides = []): Package
    {
        $form = $overrides + [
            'name' => 'Home Fibre',
            'description' => 'Home internet',
            'type' => 'pppoe',
            'status' => 'live',
            'price' => '50000',
            'duration_value' => '1',
            'duration_unit' => 'day',
            'speed_unit' => 'mbps',
            'download' => '10',
            'upload' => '5',
            'burst_enabled' => '0',
            'data_cap' => '',
            'data_cap_unit' => 'gb',
            'device_limit' => '1',
        ];

        $this->get(route('packages.create'))->assertOk();
        $this->post(route('packages.store'), $form)->assertSessionHasNoErrors()->assertRedirect();

        return $this->as($this->account, fn () => Package::query()->where('name', $form['name'])->sole());
    }

    protected function connectRouter(array $services = ['pppoe']): MikrotikDevice
    {
        $form = ['name' => 'Tower', 'host' => '8.8.4.4', 'ssh_port' => 22];

        $this->get(route('routers.index'))->assertOk();
        $this->from(route('routers.index'))->post(route('routers.store'), $form)->assertRedirect(route('password.confirm'));
        $this->post(route('password.confirm'), ['password' => self::PASSWORD])->assertRedirect(route('routers.index'));
        $this->post(route('routers.store'), $form)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->device = $this->as($this->account, fn () => MikrotikDevice::query()->sole());

        $this->post(route('routers.setup', $this->device), ['mode' => 'managed'])
            ->assertSessionMissing('error')
            ->assertRedirect(route('routers.show', $this->device));
        $page = $this->get(route('routers.show', $this->device))->assertOk()->getContent();
        $this->assertSame(1, preg_match('#/router-setup/([A-Za-z0-9]{48})#', $page, $match));

        // The router itself fetches the setup script, without the operator's session.
        $this->asMachine(fn () => $this->get(route('router-setup.download', $match[1])))->assertOk();

        $this->post(route('routers.check', $this->device))->assertSessionHas('success');
        $this->post(route('routers.services', $this->device), [
            'services' => $services,
            'ports' => 'ether2, ether3',
            'subnet' => '10.10.0.0/22',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $connection = $this->as($this->account, fn () => RouterConnection::query()->sole());
        $this->assertSame(RouterConnectionStatus::Online, $connection->status);
        $this->assertSame(in_array('pppoe', $services, true), (bool) $connection->pppoe_enabled);
        $this->assertSame(in_array('hotspot', $services, true), (bool) $connection->hotspot_enabled);

        return $this->device;
    }

    protected function createSubscriber(array $overrides = []): Subscriber
    {
        $form = $overrides + [
            'type' => 'pppoe',
            'name' => 'Alice Nakato',
            'username' => 'alice',
            'access_password' => 'secret-pass',
            'phone' => '+256700123456',
            'package_id' => $this->package->id,
            'mikrotik_device_id' => $this->device->id,
        ];

        $this->get(route('subscribers.create'))->assertOk();
        $this->post(route('subscribers.store'), $form)->assertSessionHasNoErrors()->assertRedirect();

        return $this->as($this->account, fn () => Subscriber::query()->where('username', $form['username'])->sole());
    }

    protected function startPayment(Subscriber $subscriber, string $amount = '50000'): Payment
    {
        $this->get(route('payments.create', ['subscriber_id' => $subscriber->id]))->assertOk();
        $this->post(route('payments.store'), [
            'method' => 'mobile_money',
            'purpose' => 'renewal',
            'subscriber_id' => $subscriber->id,
            'amount' => $amount,
            'payer_phone' => $subscriber->phone,
            'renews_service' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return $this->as($this->account, fn () => $subscriber->payments()->latest('id')->firstOrFail());
    }

    /** Build the simulator callback once so it can be replayed unchanged. */
    protected function simulatorCallback(Payment $payment): Closure
    {
        $callback = app(TenantContext::class)->runAs((int) $payment->account_id, function () use ($payment) {
            $integration = Integration::query()->where('provider', SimulatorGateway::PROVIDER)->where('kind', 'payment')->sole();

            return app(SimulatorGateway::class)->callbackFor($integration, $payment);
        });
        $header = (string) config('payments.simulator.signature_header');

        return fn (): TestResponse => $this->asMachine(fn () => $this->call('POST', $callback->getPathInfo(), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_'.strtoupper(str_replace('-', '_', $header)) => $callback->header($header),
        ], $callback->getContent()));
    }

    protected function radius(string $endpoint, array $attributes, ?MikrotikDevice $router = null): TestResponse
    {
        $ip = $this->tunnelIp($router ?? $this->device);

        return $this->asMachine(function () use ($endpoint, $attributes, $ip) {
            $response = $this->withToken(self::BRIDGE_SECRET)->postJson("/api/radius/{$endpoint}?tunnel_ip={$ip}", $attributes);
            $this->flushHeaders();

            return $response;
        });
    }

    protected function authorize(Subscriber $subscriber, string $service = 'Framed-User', array $extra = []): TestResponse
    {
        return $this->radius('authorize', $extra + [
            'User-Name' => $subscriber->username,
            'User-Password' => $subscriber->access_password,
            'Service-Type' => $service,
        ]);
    }

    protected function accounting(Subscriber $subscriber, string $status, string $id = '81a00001', array $extra = []): TestResponse
    {
        return $this->radius('accounting', $extra + [
            'Acct-Status-Type' => $status,
            'User-Name' => $subscriber->username,
            'Acct-Session-Id' => $id,
            'Acct-Unique-Session-Id' => 'e2e-'.$id,
            'Framed-IP-Address' => '10.10.0.5',
            'Service-Type' => 'Framed-User',
        ]);
    }

    /**
     * Send a request as an outside system. The browser session is set aside
     * and put back afterwards.
     */
    protected function asMachine(Closure $request): TestResponse
    {
        $this->startSession();
        $session = $this->app['session.store']->all();
        $this->leaveConsole();

        try {
            return $request();
        } finally {
            $this->leaveConsole();
            $this->withSession($session);
        }
    }

    protected function leaveConsole(): void
    {
        $this->newBrowser();
        $this->flushHeaders();
    }

    protected function returnToConsole(): void
    {
        $this->leaveConsole();
        $this->post('/login', ['email' => $this->owner->email, 'password' => self::PASSWORD])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->owner);
        $this->post(route('password.confirm'), ['password' => self::PASSWORD])->assertSessionHasNoErrors();
    }

    protected function runSchedule(string $name): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === $name);
        $this->assertNotNull($event, "The {$name} schedule is not registered.");

        $this->startSession();
        $session = $this->app['session.store']->all();
        $this->leaveConsole();
        $event->run($this->app);
        $this->withSession($session);
    }
}
