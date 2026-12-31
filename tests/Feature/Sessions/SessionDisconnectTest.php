<?php

namespace Tests\Feature\Sessions;

use App\Contracts\SessionController;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\RouterConnection;
use App\Models\Subscriber;
use App\Services\Sessions\DisconnectReply;
use App\Services\Sessions\DisconnectRequest;
use App\Services\Sessions\DisconnectTransport;
use App\Services\Sessions\FakeDisconnectTransport;
use App\Services\Sessions\RadiusPacket;
use App\Services\Sessions\RadiusSessionController;
use App\Services\Sessions\SessionDisconnectException;
use App\Services\Sessions\UdpDisconnectTransport;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SessionDisconnectTest extends TestCase
{
    use BuildsSessions, RefreshDatabase;

    private Account $account;

    private MikrotikDevice $router;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = $this->account();
        $this->router = $this->router($this->account);
        $this->tenant($this->account);
    }

    public function test_sends_a_signed_request_to_the_tunnel_address(): void
    {
        config(['network.radius.coa_port' => 3800]);
        $session = $this->online($this->router, $this->subscriber($this->account, ['username' => 'grace']));
        $connection = RouterConnection::query()->where('mikrotik_device_id', $this->router->id)->firstOrFail();

        $controller = app(SessionController::class);
        $this->assertInstanceOf(RadiusSessionController::class, $controller);
        $controller->disconnect($session);

        $request = $this->transport()->requests[0];
        $this->assertSame($connection->tunnel_ip, $request->host);
        $this->assertSame(3800, $request->port);
        $this->assertSame('radius-secret-'.$this->router->id, $request->secret);
        $this->assertSame([
            RadiusPacket::USER_NAME => 'grace',
            RadiusPacket::ACCT_SESSION_ID => $session->acct_session_id,
        ], $request->attributes);
        $this->assertNotNull($session->stopped_at);
        $this->assertSame('Admin-Reset', $this->reload($session->id)->terminate_cause);
        $this->assertStringNotContainsString('radius-secret-', print_r($request, true));
    }

    public function test_hotspot_sessions_are_found_by_address(): void
    {
        $subscriber = Subscriber::factory()->hotspot()->create(['account_id' => $this->account->id]);
        $session = $this->online($this->router, $subscriber, ['service_type' => null, 'framed_ip' => '10.10.0.9']);

        app(SessionController::class)->disconnect($session);

        $this->assertSame([RadiusPacket::FRAMED_IP_ADDRESS => inet_pton('10.10.0.9')], $this->transport()->requests[0]->attributes);
    }

    public function test_unknown_sessions_fall_back_to_the_address(): void
    {
        $session = $this->online($this->router, null, ['service_type' => null]);
        $this->transport()->responder = fn (DisconnectRequest $request) => new DisconnectReply(isset($request->attributes[RadiusPacket::FRAMED_IP_ADDRESS]));

        app(SessionController::class)->disconnect($session);

        $this->assertCount(2, $this->transport()->requests);
        $this->assertNotNull($this->reload($session->id)->stopped_at);
    }

    public function test_a_refusal_keeps_the_session_open(): void
    {
        $session = $this->online($this->router, $this->subscriber($this->account));
        $this->transport()->responder = fn () => new DisconnectReply(false, 401);

        try {
            app(SessionController::class)->disconnect($session);
            $this->fail('A refused disconnect should throw.');
        } catch (SessionDisconnectException) {
            $this->assertNull($this->reload($session->id)->stopped_at);
        }
    }

    public function test_a_session_the_router_no_longer_has_is_closed(): void
    {
        $session = $this->online($this->router, $this->subscriber($this->account));
        $this->transport()->responder = fn () => new DisconnectReply(false, DisconnectReply::SESSION_NOT_FOUND);

        app(SessionController::class)->disconnect($session);

        $this->assertNotNull($this->reload($session->id)->stopped_at);
    }

    public function test_ended_sessions_are_left_alone(): void
    {
        $session = $this->online($this->router, null, ['stopped_at' => now()]);

        app(SessionController::class)->disconnect($session);

        $this->assertSame([], $this->transport()->requests);
    }

    public function test_needs_a_tunnel_connection(): void
    {
        $session = $this->online($this->router($this->account, 'Loose', connected: false));

        $this->expectException(SessionDisconnectException::class);
        app(SessionController::class)->disconnect($session);
    }

    public function test_refuses_addresses_outside_the_tunnel(): void
    {
        RouterConnection::query()->where('mikrotik_device_id', $this->router->id)->update(['tunnel_ip' => '8.8.8.8']);

        try {
            app(SessionController::class)->disconnect($this->online($this->router));
            $this->fail('An outside address should be refused.');
        } catch (SessionDisconnectException) {
            $this->assertSame([], $this->transport()->requests);
        }
    }

    public function test_disconnects_every_session_of_a_subscriber(): void
    {
        $subscriber = $this->subscriber($this->account);
        $first = $this->online($this->router, $subscriber);
        $second = $this->online($this->router, $subscriber);
        $other = $this->online($this->router, $this->subscriber($this->account));

        app(SessionController::class)->disconnectSubscriber($subscriber);

        $this->assertSame([$first->id, $second->id], $this->transport()->sessionIds());
        $this->assertNull($this->reload($other->id)->stopped_at);
    }

    public function test_cannot_disconnect_another_accounts_session(): void
    {
        $rival = $this->account('Rival');
        $session = $this->online($this->router($rival, 'Rival Router'));

        $this->expectException(ModelNotFoundException::class);
        app(SessionController::class)->disconnect($session);
    }

    public function test_fake_driver_is_refused_in_production(): void
    {
        $this->assertInstanceOf(FakeDisconnectTransport::class, app(DisconnectTransport::class));

        $this->app->forgetInstance(DisconnectTransport::class);
        $this->app['env'] = 'production';

        try {
            $this->expectException(SessionDisconnectException::class);
            app(DisconnectTransport::class);
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_encodes_and_verifies_radius_packets(): void
    {
        $packet = RadiusPacket::disconnectRequest(18, [RadiusPacket::USER_NAME => 'alice'], 'secret');

        $this->assertSame(27, strlen($packet));
        $this->assertSame(40, ord($packet[0]));
        $this->assertSame(18, ord($packet[1]));
        $body = substr($packet, 20);
        $this->assertSame(md5(substr($packet, 0, 4).str_repeat("\0", 16).$body.'secret', true), substr($packet, 4, 16));

        $ack = $this->answer($packet, RadiusPacket::DISCONNECT_ACK, 'secret');
        $this->assertTrue(RadiusPacket::disconnectReply($ack, $packet, 'secret')->accepted);
        $this->assertNull(RadiusPacket::disconnectReply($ack, $packet, 'wrong'));

        $nak = $this->answer($packet, RadiusPacket::DISCONNECT_NAK, 'secret', 503);
        $this->assertTrue(RadiusPacket::disconnectReply($nak, $packet, 'secret')->sessionGone());

        $signed = RadiusPacket::disconnectRequest(1, [RadiusPacket::USER_NAME => 'alice'], 'secret', true);
        $unsigned = substr($signed, 0, 4).str_repeat("\0", 16).substr($signed, 20, -16).str_repeat("\0", 16);
        $this->assertSame(hash_hmac('md5', $unsigned, 'secret', true), substr($signed, -16));
    }

    public function test_udp_driver_talks_to_a_router(): void
    {
        config(['sessions.disconnect.bind_address' => '127.0.0.1', 'sessions.disconnect.timeout' => 2, 'sessions.disconnect.attempts' => 1]);

        $probe = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $script = <<<'PHP'
            $s = stream_socket_server('udp://127.0.0.1:'.$argv[1], $e, $m, STREAM_SERVER_BIND);
            echo "ready\n";
            $p = stream_socket_recvfrom($s, 4096, 0, $peer);
            $h = chr(41).$p[1].pack('n', 20);
            stream_socket_sendto($s, $h.md5($h.substr($p, 4, 16).'secret', true), 0, $peer);
            PHP;

        $process = proc_open([PHP_BINARY, '-r', $script, (string) $port], [1 => ['pipe', 'w']], $pipes);

        try {
            $this->assertSame("ready\n", fgets($pipes[1]));

            $reply = (new UdpDisconnectTransport)->send(new DisconnectRequest('127.0.0.1', $port, 'secret', [RadiusPacket::USER_NAME => 'alice'], 1));
            $this->assertTrue($reply->accepted);
        } finally {
            proc_close($process);
        }
    }

    public function test_udp_driver_reports_silence(): void
    {
        config(['sessions.disconnect.bind_address' => 'auto', 'sessions.disconnect.timeout' => 0.1, 'sessions.disconnect.attempts' => 1]);

        $silent = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
        $port = (int) substr(strrchr(stream_socket_get_name($silent, false), ':'), 1);

        try {
            $this->expectException(SessionDisconnectException::class);
            (new UdpDisconnectTransport)->send(new DisconnectRequest('127.0.0.1', $port, 'secret', [RadiusPacket::USER_NAME => 'alice'], 1));
        } finally {
            fclose($silent);
        }
    }

    private function answer(string $request, int $code, string $secret, ?int $cause = null): string
    {
        $body = $cause === null ? '' : chr(101).chr(6).pack('N', $cause);
        $body .= chr(80).chr(18).str_repeat("\0", 16);
        $header = chr($code).$request[1].pack('n', 20 + strlen($body));
        $requestAuthenticator = substr($request, 4, 16);
        $body = substr($body, 0, -16).hash_hmac('md5', $header.$requestAuthenticator.$body, $secret, true);

        return $header.md5($header.$requestAuthenticator.$body.$secret, true).$body;
    }
}
