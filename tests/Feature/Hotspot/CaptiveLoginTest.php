<?php

namespace Tests\Feature\Hotspot;

use App\Contracts\VoucherService;
use App\Models\AuditLog;
use App\Models\MikrotikDevice;
use App\Models\Subscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class CaptiveLoginTest extends TestCase
{
    use BuildsHotspot, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHotspot();
    }

    public function test_username_and_password_login_hands_off_to_the_router(): void
    {
        [$account, $router] = $this->hotspotAccount();
        $this->as($account, fn () => Subscriber::factory()->hotspot()->create(['username' => 'guest1', 'access_password' => 'pass-1234']));

        $this->get($this->portal($account, $router, 'show', $this->arrival()));
        $page = $this->post($this->portal($account, $router, 'login'), ['username' => 'guest1', 'password' => 'pass-1234'])
            ->assertSessionHasNoErrors()->headers->get('Location');

        $this->get($page)->assertOk()
            ->assertSee('action="http://10.10.2.1/login"', false)
            ->assertSee('name="password" value="pass-1234"', false)
            ->assertDontSee('data-credential', false);

        $this->newBrowser();
        $this->get($page)->assertNotFound();
    }

    public function test_bad_expired_and_foreign_logins_are_refused(): void
    {
        [$account, $router] = $this->hotspotAccount();
        [$rival] = $this->hotspotAccount('Rival');
        $this->as($account, fn () => Subscriber::factory()->hotspot()->expired()->create(['username' => 'old', 'access_password' => 'pass-1234']));
        $this->as($rival, fn () => Subscriber::factory()->hotspot()->create(['username' => 'rival', 'access_password' => 'pass-1234']));

        $url = $this->portal($account, $router, 'login');
        $this->post($url, ['username' => 'old', 'password' => 'wrong'])->assertSessionHasErrors(['login' => 'The username or password is incorrect.']);
        $this->post($url, ['username' => 'old', 'password' => 'pass-1234'])->assertSessionHasErrors(['login' => 'Your package has expired. Buy a new one to get online.']);
        $this->post($url, ['username' => 'rival', 'password' => 'pass-1234'])->assertSessionHasErrors(['login' => 'The username or password is incorrect.']);
        $this->assertNull(session()->getOldInput('password'));

        $this->followingRedirects()->post($url, ['username' => 'rival', 'password' => 'pass-1234'])
            ->assertOk()->assertSee('The username or password is incorrect.');
    }

    public function test_voucher_login_is_hidden_until_vouchers_are_bound(): void
    {
        $this->unbindVouchers();
        [$account, $router] = $this->hotspotAccount();

        $this->get($this->portal($account, $router))->assertOk()->assertDontSee('data-panel="voucher"', false);
        $this->post($this->portal($account, $router, 'voucher'), ['code' => 'ABC123'])->assertNotFound();
    }

    public function test_voucher_login_redeems_and_shows_credentials(): void
    {
        [$account, $router] = $this->hotspotAccount();
        $subscriber = $this->as($account, fn () => Subscriber::factory()->hotspot()->create(['username' => 'voucher1', 'access_password' => 'vpass-99']));

        $vouchers = $this->mock(VoucherService::class);
        $vouchers->shouldReceive('redeem')->once()
            ->with('GOOD-CODE', null, Mockery::on(fn ($device) => $device instanceof MikrotikDevice && $device->is($router)), 'AA:BB:CC:DD:EE:FF')
            ->andReturn($subscriber);
        $vouchers->shouldReceive('redeem')->with('USED-CODE', null, Mockery::any(), 'AA:BB:CC:DD:EE:FF')
            ->andThrow(ValidationException::withMessages(['code' => 'This voucher has already been used.']));

        $this->get($this->portal($account, $router, 'show', $this->arrival()))->assertSee('data-panel="voucher"', false);

        $this->post($this->portal($account, $router, 'voucher'), ['code' => 'USED-CODE'])
            ->assertSessionHasErrors(['code' => 'This voucher has already been used.']);

        $page = $this->post($this->portal($account, $router, 'voucher'), ['code' => 'GOOD-CODE'])->headers->get('Location');
        $this->get($page)->assertOk()->assertSee('Voucher accepted')->assertSee('vpass-99')->assertSee('action="http://10.10.2.1/login"', false);

        $log = $this->as($account, fn () => AuditLog::query()->where('action', 'hotspot.voucher_login')->sole());
        $this->assertStringNotContainsString('GOOD-CODE', json_encode($log->getAttributes()));
    }

    public function test_a_voucher_result_from_another_account_is_refused(): void
    {
        [$account, $router] = $this->hotspotAccount();
        [$rival] = $this->hotspotAccount('Rival');
        $foreign = $this->as($rival, fn () => Subscriber::factory()->hotspot()->create());
        $this->mock(VoucherService::class)->shouldReceive('redeem')->andReturn($foreign);

        $this->post($this->portal($account, $router, 'voucher'), ['code' => 'ANY'])->assertSessionHasErrors('code');
    }

    public function test_login_is_limited_per_ip_and_per_phone(): void
    {
        config(['hotspot.limits.login' => ['per_ip' => 100, 'per_phone' => 2, 'per_identifier' => 100]]);
        [$account, $router] = $this->hotspotAccount();
        $this->as($account, function () {
            Subscriber::factory()->hotspot()->create(['username' => 'one', 'phone' => '+256700111222']);
            Subscriber::factory()->hotspot()->create(['username' => 'two', 'phone' => '+256700111222']);
        });
        $url = $this->portal($account, $router, 'login');

        $this->post($url, ['username' => 'one', 'password' => 'x'])->assertRedirect();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.2'])->post($url, ['username' => 'two', 'password' => 'x'])->assertRedirect();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.3'])->post($url, ['username' => 'one', 'password' => 'x'])
            ->assertStatus(429)->assertSee('Too many attempts');

        config(['hotspot.limits.login.per_ip' => 1]);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->post($url, ['username' => 'a', 'password' => 'x'])->assertRedirect();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->post($url, ['username' => 'b', 'password' => 'x'])->assertStatus(429);
    }

    public function test_purchase_is_limited_per_phone_and_per_ip(): void
    {
        config(['hotspot.limits.purchase' => ['per_ip' => 3, 'per_phone' => 2]]);
        [$account, $router] = $this->hotspotAccount();
        $package = $this->package($account);
        $url = $this->portal($account, $router, 'purchase');

        $this->post($url, ['package_id' => $package->id, 'phone' => '0700123456'])->assertRedirect();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.2'])->post($url, ['package_id' => $package->id, 'phone' => '+256 700 123456'])->assertRedirect();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.3'])->post($url, ['package_id' => $package->id, 'phone' => '256700123456'])->assertStatus(429);

        foreach ([1, 2, 3] as $n) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])->post($url, ['package_id' => $package->id, 'phone' => '070099900'.$n])->assertRedirect();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])->post($url, ['package_id' => $package->id, 'phone' => '0700999009'])->assertStatus(429);
    }

    public function test_voucher_attempts_are_limited(): void
    {
        config(['hotspot.limits.voucher' => ['per_ip' => 2, 'per_identifier' => 10]]);
        [$account, $router] = $this->hotspotAccount();
        $this->mock(VoucherService::class)->shouldReceive('redeem')
            ->andThrow(ValidationException::withMessages(['code' => 'Invalid code.']));
        $url = $this->portal($account, $router, 'voucher');

        $this->post($url, ['code' => 'A1'])->assertRedirect();
        $this->post($url, ['code' => 'A2'])->assertRedirect();
        $this->post($url, ['code' => 'A3'])->assertStatus(429);
    }

    public function test_portal_pages_are_throttled(): void
    {
        config(['hotspot.limits.pages_per_ip' => 1]);
        [$account, $router] = $this->hotspotAccount();

        $this->get($this->portal($account, $router))->assertOk();
        $this->get($this->portal($account, $router))->assertStatus(429);
    }
}
