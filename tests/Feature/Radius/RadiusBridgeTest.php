<?php

namespace Tests\Feature\Radius;

use App\Models\AccessAttempt;
use App\Models\NetworkSession;
use App\Models\RouterConnection;
use App\Models\User;
use App\Services\Radius\ChallengeVerifier;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class RadiusBridgeTest extends TestCase
{
    use BuildsRadius, RefreshDatabase;

    private const SECRET = 'bridge-secret-for-tests-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        config(['radius.bridge.secret' => self::SECRET]);
    }

    public function test_the_bridge_requires_the_shared_secret(): void
    {
        [$account, $router] = $this->isp();
        $ip = $this->tunnelIp($router);

        foreach (['client', 'authorize', 'accounting'] as $endpoint) {
            $url = "/api/radius/{$endpoint}?tunnel_ip={$ip}";
            $this->postJson($url)->assertUnauthorized();
            $this->withToken('wrong')->postJson($url)->assertUnauthorized();
        }

        $this->flushHeaders();
        $this->actingAs(User::factory()->create(['account_id' => $account->id, 'role' => 'owner']))
            ->postJson("/api/radius/client?tunnel_ip={$ip}")
            ->assertUnauthorized();

        config(['radius.bridge.secret' => null]);
        $this->withToken('')->postJson("/api/radius/client?tunnel_ip={$ip}")->assertStatus(503);
    }

    public function test_repeated_bad_secrets_are_throttled_and_addresses_can_be_limited(): void
    {
        config(['radius.bridge.failed_attempts_per_minute' => 2]);
        $this->postJson('/api/radius/client')->assertUnauthorized();
        $this->postJson('/api/radius/client')->assertUnauthorized();
        $this->postJson('/api/radius/client')->assertStatus(429);

        config(['radius.bridge.allowed_ips' => ['192.0.2.10']]);
        $this->withToken(self::SECRET)->postJson('/api/radius/client')->assertForbidden();
    }

    public function test_the_client_lookup_returns_the_routers_secret(): void
    {
        [, $router] = $this->isp();
        $ip = $this->tunnelIp($router);
        app(TenantContext::class)->set(null);

        $this->withBasicAuth('freeradius', self::SECRET)
            ->post("/api/radius/client?tunnel_ip={$ip}")
            ->assertOk()
            ->assertJsonPath('control:FreeRADIUS-Client-Secret.value.0', 'router-secret-'.$router->id)
            ->assertJsonPath('control:FreeRADIUS-Client-IP-Address.value.0', $ip);

        $this->bridge('client', '10.200.9.9')->assertNotFound();
        $this->bridge('client', 'not-an-ip')->assertStatus(422);

        app(TenantContext::class)->set((int) $router->account_id);
        RouterConnection::query()->update(['setup_token_hash' => str_repeat('a', 64)]);
        $this->bridge('client', $ip)->assertNotFound();
    }

    public function test_pap_logins_are_accepted_or_refused(): void
    {
        [$account, $router] = $this->isp(subscriber: ['access_password' => ' spaced pass ']);
        $ip = $this->tunnelIp($router);
        app(TenantContext::class)->set(null);

        $this->bridge('authorize', $ip, [
            'User-Name' => 'alice',
            'User-Password' => ' spaced pass ',
            'Service-Type' => 'Framed-User',
            'Calling-Station-Id' => 'AA:BB:CC:DD:EE:FF',
        ])->assertOk()
            ->assertJsonPath('reply:Mikrotik-Rate-Limit.value.0', '5000k/10000k')
            ->assertJsonPath('reply:Mikrotik-Rate-Limit.do_xlat', false)
            ->assertJsonPath('reply:Acct-Interim-Interval.value.0', 300);

        $this->bridge('authorize', $ip, ['User-Name' => 'alice', 'User-Password' => 'spaced pass'])
            ->assertUnauthorized();

        $this->withToken(self::SECRET)->postJson('/api/radius/authorize', [
            'tunnel_ip' => $ip,
            'username' => 'alice',
            'password' => ' spaced pass ',
        ])->assertOk();

        app(TenantContext::class)->set($account);
        $this->assertSame('bad_credentials', AccessAttempt::query()->sole()->reason);
    }

    public function test_chap_logins_are_verified(): void
    {
        [, $router] = $this->isp();
        $ip = $this->tunnelIp($router);
        $challenge = random_bytes(16);
        $response = fn (string $password) => '0x'.bin2hex("\x07".md5("\x07".$password.$challenge, true));

        $this->bridge('authorize', $ip, [
            'User-Name' => 'alice',
            'CHAP-Password' => $response('secret-pass'),
            'CHAP-Challenge' => '0x'.bin2hex($challenge),
        ])->assertOk();

        $octets = fn (string $bytes) => ['type' => 'octets', 'value' => [mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1')]];
        $this->withToken(self::SECRET)->postJson("/api/radius/authorize?tunnel_ip={$ip}", [
            'User-Name' => ['type' => 'string', 'value' => ['alice']],
            'CHAP-Password' => $octets(hex2bin(substr($response('secret-pass'), 2))),
            'CHAP-Challenge' => $octets($challenge),
        ])->assertOk();

        $this->bridge('authorize', $ip, [
            'User-Name' => 'alice',
            'CHAP-Password' => $response('wrong'),
            'CHAP-Challenge' => '0x'.bin2hex($challenge),
        ])->assertUnauthorized();
    }

    public function test_mschapv2_logins_are_verified(): void
    {
        // RFC 2759 section 9.2.
        $challenge = hex2bin('5B5D7C7D7B3F2F3E3C2C602132262628');
        $response = "\x01\x00".hex2bin('21402324255E262A28295F2B3A337C7E').str_repeat("\0", 8).hex2bin('82309ECD8D708B5EA08FAA3981CD83544233114A3D85D6DF');

        $proof = (new ChallengeVerifier)->msChapV2('User', 'clientPass', $response, $challenge);
        $this->assertSame("\x01S=407A5589115FD0D6209F510FE9C04566932CDA56", hex2bin(substr($proof['MS-CHAP2-Success'], 2)));

        [, $router] = $this->isp(subscriber: ['username' => 'User', 'access_password' => 'clientPass']);
        $ip = $this->tunnelIp($router);
        $payload = [
            'User-Name' => 'User',
            'MS-CHAP-Challenge' => '0x'.bin2hex($challenge),
            'MS-CHAP2-Response' => '0x'.bin2hex($response),
        ];

        $this->bridge('authorize', $ip, $payload)
            ->assertOk()
            ->assertJsonPath('reply:MS-CHAP2-Success.value.0', $proof['MS-CHAP2-Success'])
            ->assertJsonPath('reply:MS-MPPE-Send-Key.value.0', $proof['MS-MPPE-Send-Key']);

        $this->bridge('authorize', $ip, [...$payload, 'MS-CHAP-Challenge' => '0x'.str_repeat('00', 16)])
            ->assertUnauthorized();
    }

    public function test_accounting_records_are_stored(): void
    {
        [$account, $router, $subscriber] = $this->isp();
        $ip = $this->tunnelIp($router);
        app(TenantContext::class)->set(null);

        $base = [
            'User-Name' => 'alice',
            'Acct-Session-Id' => '81a00001',
            'Acct-Unique-Session-Id' => 'unique-1',
            'Framed-IP-Address' => '10.10.0.5',
            'Calling-Station-Id' => 'aa:bb:cc:dd:ee:ff',
            'Service-Type' => 'Framed-User',
        ];

        $this->bridge('accounting', $ip, [...$base, 'Acct-Status-Type' => 'Start'])->assertNoContent();
        $update = [...$base, 'Acct-Status-Type' => 'Interim-Update', 'Acct-Input-Octets' => 100, 'Acct-Output-Octets' => 200, 'Acct-Output-Gigawords' => 1];
        $this->bridge('accounting', $ip, $update)->assertNoContent();
        $this->bridge('accounting', $ip, $update)->assertNoContent();
        $this->bridge('accounting', $ip, [...$update, 'Acct-Status-Type' => 'Stop', 'Acct-Terminate-Cause' => 'User-Request'])->assertNoContent();
        $this->bridge('accounting', $ip, ['Acct-Status-Type' => 'Start'])->assertStatus(422);

        app(TenantContext::class)->set($account);
        $session = NetworkSession::query()->sole();
        $this->assertSame('unique-1', $session->session_key);
        $this->assertSame('81a00001', $session->acct_session_id);
        $this->assertSame('10.10.0.5', $session->framed_ip);
        $this->assertSame('AA:BB:CC:DD:EE:FF', $session->mac_address);
        $this->assertSame('User-Request', $session->terminate_cause);
        $this->assertSame(4_294_967_296 + 300, $subscriber->fresh()->data_used_bytes);

        $this->bridge('accounting', $ip, [...$base, 'Acct-Unique-Session-Id' => 'unique-2', 'Acct-Status-Type' => 'Start'])->assertNoContent();
        $this->bridge('accounting', $ip, ['Acct-Status-Type' => 'Accounting-On'])->assertNoContent();
        $this->assertSame(0, NetworkSession::query()->online()->count());
    }

    public function test_each_tunnel_address_reaches_only_its_own_account(): void
    {
        [$first, $router, $subscriber] = $this->isp('First');
        [$second, $otherRouter, $otherSubscriber] = $this->isp('Second', ['access_password' => 'second-pass']);
        $firstIp = $this->tunnelIp($router);
        $secondIp = $this->tunnelIp($otherRouter);
        app(TenantContext::class)->set(null);

        $this->bridge('authorize', $secondIp, ['User-Name' => 'alice', 'User-Password' => 'secret-pass'])->assertUnauthorized();
        $this->bridge('authorize', $secondIp, ['User-Name' => 'alice', 'User-Password' => 'second-pass'])->assertOk();
        $this->bridge('accounting', $firstIp, [
            'User-Name' => 'alice',
            'Acct-Session-Id' => '1',
            'Acct-Status-Type' => 'Stop',
            'Acct-Input-Octets' => 50,
            'NAS-IP-Address' => $secondIp,
        ])->assertNoContent();

        $tenant = app(TenantContext::class);
        $this->assertNull($tenant->id());

        $tenant->set($first);
        $this->assertSame(50, $subscriber->fresh()->data_used_bytes);
        $this->assertSame(0, AccessAttempt::query()->count());

        $tenant->set($second);
        $this->assertSame(0, $otherSubscriber->fresh()->data_used_bytes);
        $this->assertSame(0, NetworkSession::query()->count());
        $this->assertSame(1, AccessAttempt::query()->count());
    }

    /** @param array<string, int|string> $attributes */
    private function bridge(string $endpoint, string $ip, array $attributes = []): TestResponse
    {
        $body = array_map(fn ($value) => ['type' => is_int($value) ? 'integer' : 'string', 'value' => [$value]], $attributes);

        return $this->withToken(self::SECRET)->postJson("/api/radius/{$endpoint}?tunnel_ip={$ip}", $body);
    }
}
