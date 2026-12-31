<?php

namespace Tests\Feature\Hotspot;

use App\Contracts\AccessAuthorizer;
use App\Contracts\PaymentService;
use App\Data\AccessRequest;
use App\Data\GatewayResult;
use App\Enums\AuditSource;
use App\Enums\PackageType;
use App\Enums\PaymentStatus;
use App\Enums\SubscriberType;
use App\Models\AuditLog;
use App\Models\Package;
use App\Models\Payment;
use App\Models\RouterConnection;
use App\Models\Subscriber;
use App\Models\Subscription;
use App\Services\Payments\GatewayException;
use App\Services\Payments\PaymentException;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CaptivePortalTest extends TestCase
{
    use BuildsHotspot, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHotspot();
    }

    public function test_portal_lists_only_sellable_hotspot_packages_for_the_router(): void
    {
        [$account, $router] = $this->hotspotAccount();
        $other = $this->hotspotRouter($account);

        $this->package($account, ['name' => 'Daily Pass', 'price_minor' => 1500, 'download_kbps' => 5000, 'upload_kbps' => 2000]);
        $this->package($account, ['name' => 'Data Bundle', 'type' => PackageType::DataBundle, 'data_cap_bytes' => 2_000_000_000]);
        $limited = $this->package($account, ['name' => 'Here Only']);
        $elsewhere = $this->package($account, ['name' => 'Elsewhere']);
        $this->as($account, function () use ($limited, $elsewhere, $router, $other) {
            $limited->routers()->attach($router->id);
            $elsewhere->routers()->attach($other->id);
        });

        $this->package($account, ['name' => 'Hidden One', 'status' => 'hidden']);
        $this->package($account, ['name' => 'Off One', 'status' => 'off']);
        $this->package($account, ['name' => 'Free One', 'price_minor' => 0]);
        $this->package($account, ['name' => 'Home Fibre', 'type' => PackageType::Pppoe]);
        $archived = $this->package($account, ['name' => 'Archived One']);
        $this->as($account, fn () => $archived->delete());

        [$rival] = $this->hotspotAccount('Rival');
        $this->package($rival, ['name' => 'Rival Pass']);

        $response = $this->get($this->portal($account, $router))->assertOk();

        $response->assertSee('Daily Pass')
            ->assertSee('UGX 1,500')
            ->assertSee('1 day')
            ->assertSee('5 Mbps down / 2 Mbps up')
            ->assertSee('Unlimited data')
            ->assertSee('Data Bundle')
            ->assertSee('2 GB')
            ->assertSee('Here Only');

        foreach (['Elsewhere', 'Hidden One', 'Off One', 'Free One', 'Home Fibre', 'Archived One', 'Rival Pass'] as $name) {
            $response->assertDontSee($name);
        }
    }

    public function test_portal_requires_a_hotspot_router_of_that_account(): void
    {
        [$account, $router] = $this->hotspotAccount();
        [, $foreign] = $this->hotspotAccount('Rival');
        $disabled = $this->hotspotRouter($account, ['hotspot_enabled' => false]);
        $bare = $this->hotspotRouter($account);
        $this->as($account, fn () => RouterConnection::query()->where('mikrotik_device_id', $bare->id)->delete());

        $this->get($this->portal($account, $foreign))->assertNotFound();
        $this->get($this->portal($account, $disabled))->assertNotFound();
        $this->get($this->portal($account, $bare))->assertNotFound();
        $this->get('/captive/missing/'.$router->id)->assertNotFound();
        $this->post($this->portal($account, $foreign, 'purchase'), ['package_id' => 1, 'phone' => '0700123456'])->assertNotFound();
    }

    public function test_a_signed_in_staff_member_of_another_account_sees_the_portal_account(): void
    {
        [$account, $router] = $this->hotspotAccount();
        $this->package($account, ['name' => 'Acme Pass']);
        [$rival] = $this->hotspotAccount('Rival');
        $this->package($rival, ['name' => 'Rival Pass']);

        $this->actingAs($this->member($rival))->get($this->portal($account, $router))
            ->assertOk()->assertSee('Acme Pass')->assertDontSee('Rival Pass');
    }

    public function test_inactive_workspaces_are_refused(): void
    {
        [$account, $router] = $this->hotspotAccount();
        $package = $this->package($account);
        $this->as($account, fn () => Subscription::query()->where('account_id', $account->id)->update(['status' => 'cancelled']));

        $this->get($this->portal($account, $router))->assertForbidden()->assertSee('Wi-Fi is unavailable');
        $this->post($this->portal($account, $router, 'purchase'), ['package_id' => $package->id, 'phone' => '0700123456'])->assertForbidden();
        $this->assertSame(0, $this->as($account, fn () => Subscriber::query()->count()));
    }

    public function test_portal_is_branded_and_loads_no_outside_assets(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('logos/acme.png', 'png-bytes');
        [$account, $router] = $this->hotspotAccount('Acme', [
            'brand_name' => 'Sunny Net', 'brand_color' => '#123456', 'logo_path' => 'logos/acme.png', 'support_phone' => '+256700000001',
        ]);
        $this->package($account);

        $response = $this->get($this->portal($account, $router))->assertOk()
            ->assertSee('Sunny Net')
            ->assertSee('--brand: #123456', false)
            ->assertSee('/captive/'.$account->slug.'/'.$router->id.'/logo', false)
            ->assertSee('+256700000001');

        $html = $response->getContent();
        $this->assertDoesNotMatchRegularExpression('#(src|href)="(https?:)?//#i', $html);
        $this->assertStringNotContainsString('/build/', $html);
        $this->assertStringContainsString("default-src 'none'", (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $logo = $this->get($this->portal($account, $router, 'logo'))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame('png-bytes', $logo->getContent());
    }

    public function test_a_purchase_is_polled_and_logs_the_customer_in(): void
    {
        [$account, $router] = $this->hotspotAccount('Acme', ['settings' => ['hotspot' => ['username_prefix' => 'wifi-']]]);
        $package = $this->package($account, ['price_minor' => 2000]);

        $this->get($this->portal($account, $router, 'show', $this->arrival()))->assertOk();

        $response = $this->post($this->portal($account, $router, 'purchase'), [
            'package_id' => $package->id,
            'phone' => '0700 123 456',
            'amount' => 1,
            'amount_minor' => 1,
            'price_minor' => 1,
        ]);

        $payment = $this->as($account, fn () => Payment::query()->sole());
        $subscriber = $this->as($account, fn () => Subscriber::query()->sole());

        $this->assertSame('hotspot', $payment->channel);
        $this->assertSame(2000, $payment->amount_minor);
        $this->assertSame($router->id, (int) $payment->mikrotik_device_id);
        $this->assertSame($package->id, (int) $payment->package_id);
        $this->assertSame($subscriber->id, (int) $payment->subscriber_id);
        $this->assertSame('+256700123456', $payment->payer_phone);
        $this->assertSame('AA:BB:CC:DD:EE:FF', $payment->metadata['hotspot_mac']);
        $this->assertSame(SubscriberType::Hotspot, $subscriber->type);
        $this->assertMatchesRegularExpression('/^wifi-[a-z0-9]{8}$/', $subscriber->username);
        $this->assertNull($subscriber->mac_address);

        $page = $response->headers->get('Location');
        $this->assertStringContainsString('/purchases/', $page);

        $this->get($page)->assertOk()->assertSee('Waiting for your payment')->assertDontSee($subscriber->access_password);
        $this->getJson($page.'/status')->assertOk()->assertExactJson(['status' => 'pending', 'settled' => false]);

        $this->as($account, fn () => app(PaymentService::class)->applyResult($payment, new GatewayResult(PaymentStatus::Confirmed, amount: $payment->amount())));

        $this->getJson($page.'/status')->assertOk()->assertExactJson(['status' => 'confirmed', 'settled' => true]);
        $this->get($page)->assertOk()
            ->assertSee($subscriber->username)
            ->assertSee($subscriber->access_password)
            ->assertSee('action="http://10.10.2.1/login"', false);

        $decision = app(TenantContext::class)->runAs($account, fn () => app(AccessAuthorizer::class)->authorize(
            new AccessRequest($router, $subscriber->username, $subscriber->access_password, 'AA:BB:CC:DD:EE:FF', 'hotspot'),
        ));
        $this->assertTrue($decision->accepted);

        $audit = $this->as($account, fn () => AuditLog::query()->where('action', 'hotspot.purchase.started')->sole());
        $this->assertSame(AuditSource::Portal, $audit->source);

        $this->get($this->portal($account, $router))->assertSee('You have a recent purchase.');
    }

    public function test_polling_asks_the_gateway_after_a_wait(): void
    {
        [$account, $router] = $this->hotspotAccount();
        $package = $this->package($account);

        $page = $this->post($this->portal($account, $router, 'purchase'), ['package_id' => $package->id, 'phone' => '0700123456'])->headers->get('Location');
        $this->travel(11)->seconds();

        $this->getJson($page.'/status')->assertJsonPath('status', 'confirmed');
    }

    public function test_a_failed_payment_shows_no_credentials(): void
    {
        config(['payments.simulator.auto_settle' => true]);
        [$account, $router] = $this->hotspotAccount();
        $package = $this->package($account);

        $page = $this->post($this->portal($account, $router, 'purchase'), ['package_id' => $package->id, 'phone' => '0700120000'])->headers->get('Location');
        $subscriber = $this->as($account, fn () => Subscriber::query()->sole());

        $this->getJson($page.'/status')->assertJsonPath('status', 'failed');
        $this->get($page)->assertOk()->assertSee('Payment not completed')->assertDontSee($subscriber->access_password);
    }

    public function test_purchases_belong_to_the_browser_that_started_them(): void
    {
        config(['payments.simulator.auto_settle' => true]);
        [$account, $router] = $this->hotspotAccount();
        $second = $this->hotspotRouter($account);
        $package = $this->package($account);

        $page = $this->post($this->portal($account, $router, 'purchase'), ['package_id' => $package->id, 'phone' => '0700123456'])->headers->get('Location');
        $this->get($page)->assertOk();

        $id = basename($page);
        $this->get($this->portal($account, $second, 'purchase.show', ['purchase' => $id]))->assertNotFound();

        $this->newBrowser();
        $this->get($page)->assertNotFound();
        $this->getJson($page.'/status')->assertNotFound();
        $this->get($this->portal($account, $router))->assertDontSee('You have a recent purchase.');
    }

    public function test_a_purchase_never_reuses_an_existing_subscriber(): void
    {
        config(['payments.simulator.auto_settle' => true]);
        [$account, $router] = $this->hotspotAccount();
        $package = $this->package($account);
        $existing = $this->as($account, fn () => Subscriber::factory()->hotspot()->create([
            'phone' => '+256700123456', 'mac_address' => 'AA:BB:CC:DD:EE:FF', 'access_password' => 'victim-secret',
        ]));

        $this->get($this->portal($account, $router, 'show', $this->arrival()));
        $page = $this->post($this->portal($account, $router, 'purchase'), [
            'package_id' => $package->id, 'phone' => '+256700123456', 'subscriber_id' => $existing->id,
        ])->headers->get('Location');

        $payment = $this->as($account, fn () => Payment::query()->sole());
        $this->assertNotSame($existing->id, (int) $payment->subscriber_id);
        $this->get($page)->assertOk()->assertDontSee('victim-secret');
    }

    public function test_unavailable_or_foreign_packages_cannot_be_bought(): void
    {
        [$account, $router] = $this->hotspotAccount();
        $other = $this->hotspotRouter($account);
        [$rival] = $this->hotspotAccount('Rival');
        $limited = $this->package($account);
        $this->as($account, fn () => $limited->routers()->attach($other->id));
        $archived = $this->package($account);
        $this->as($account, fn () => $archived->delete());

        $packages = [
            $this->package($rival),
            $this->package($account, ['status' => 'hidden']),
            $this->package($account, ['status' => 'off']),
            $this->package($account, ['price_minor' => 0]),
            $this->as($account, fn () => Package::factory()->create()),
            $limited,
            $archived,
        ];

        foreach ($packages as $index => $package) {
            $this->post($this->portal($account, $router, 'purchase'), ['package_id' => $package->id, 'phone' => '070012345'.$index])
                ->assertRedirect($this->portal($account, $router))
                ->assertSessionHasErrors('package_id');
        }

        $this->assertSame(0, $this->as($account, fn () => Subscriber::query()->count()));
        $this->assertSame(0, $this->as($rival, fn () => Payment::query()->count()));
    }

    public function test_terms_must_be_accepted_and_are_escaped(): void
    {
        [$account, $router] = $this->hotspotAccount('Acme', ['terms' => "Be nice.\n<script>alert(1)</script>"]);
        $package = $this->package($account);

        $this->get($this->portal($account, $router))->assertOk()
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);

        $input = ['package_id' => $package->id, 'phone' => '0700123456'];
        $this->post($this->portal($account, $router, 'purchase'), $input)->assertSessionHasErrors('terms');
        $this->assertSame(0, $this->as($account, fn () => Payment::query()->count()));

        $this->post($this->portal($account, $router, 'purchase'), $input + ['terms' => '1'])->assertSessionHasNoErrors();
        $this->assertArrayHasKey('terms_accepted_at', $this->as($account, fn () => Payment::query()->sole())->metadata);
    }

    public function test_payment_errors_are_readable_and_leave_no_subscriber(): void
    {
        [$account, $router] = $this->hotspotAccount();
        $package = $this->package($account);

        $payments = $this->mock(PaymentService::class);
        $payments->shouldReceive('initiate')->once()->ordered()->andThrow(new PaymentException('No payment gateway is configured for this workspace.'));
        $payments->shouldReceive('initiate')->once()->ordered()->andThrow(new GatewayException('down'));

        $this->post($this->portal($account, $router, 'purchase'), ['package_id' => $package->id, 'phone' => 'abc'])
            ->assertSessionHasErrors('phone');

        foreach ([1, 2] as $index) {
            $this->followingRedirects()
                ->post($this->portal($account, $router, 'purchase'), ['package_id' => $package->id, 'phone' => '070012345'.$index])
                ->assertOk()
                ->assertSee('Mobile money payments are unavailable right now.');
        }

        $this->assertSame(0, $this->as($account, fn () => Subscriber::query()->count()));
    }

    public function test_crafted_login_addresses_never_receive_credentials(): void
    {
        config(['payments.simulator.auto_settle' => true, 'hotspot.limits.purchase.per_phone' => 100]);
        [$account, $router] = $this->hotspotAccount();
        $package = $this->package($account);

        $page = $this->post($this->portal($account, $router, 'purchase'), ['package_id' => $package->id, 'phone' => '0700123456'])->headers->get('Location');
        $this->get($page)->assertOk()->assertDontSee('id="router-login"', false);

        foreach ([
            'http://evil.example/login',
            'http://10.10.0.1/login',
            'http://10.10.2.2/login',
            'http://10.10.2.1.evil.example/login',
            'http://10.10.2.1@evil.example/login',
            'http://user@10.10.2.1/login',
            'http://10.10.2.1:8080/login',
            'http://10.10.2.1/other',
            'http://10.10.2.1/login?dst=http://evil.example',
            'javascript:alert(1)',
            '//10.10.2.1/login',
        ] as $link) {
            $this->get($this->portal($account, $router, 'show', $this->arrival()));
            $this->get($this->portal($account, $router, 'show', $this->arrival($link)));
            $this->get($page)->assertOk()->assertDontSee('id="router-login"', false);
        }

        $this->get($this->portal($account, $router, 'show', $this->arrival('http://10.10.2.1:80/login')));
        $this->get($page)->assertSee('action="http://10.10.2.1/login"', false);

        $this->as($account, fn () => RouterConnection::query()->update(['service_subnet' => '10.20.0.0/22']));
        $this->get($page)->assertDontSee('id="router-login"', false);
    }
}
