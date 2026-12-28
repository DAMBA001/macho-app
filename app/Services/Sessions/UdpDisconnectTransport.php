<?php

namespace App\Services\Sessions;

class UdpDisconnectTransport implements DisconnectTransport
{
    public function send(DisconnectRequest $request): DisconnectReply
    {
        $packet = RadiusPacket::disconnectRequest(
            random_int(0, 255),
            $request->attributes,
            $request->secret,
            (bool) config('sessions.disconnect.message_authenticator'),
        );

        $timeout = max(0.1, min(10.0, (float) config('sessions.disconnect.timeout', 2)));
        $attempts = max(1, min(5, (int) config('sessions.disconnect.attempts', 2)));

        $options = [];
        $bind = $this->bindAddress();

        if ($bind !== null) {
            $options['socket'] = ['bindto' => $bind.':0'];
        }

        $socket = @stream_socket_client(
            "udp://{$request->host}:{$request->port}",
            $errno,
            $error,
            $timeout,
            STREAM_CLIENT_CONNECT,
            stream_context_create($options),
        );

        if ($socket === false) {
            throw new SessionDisconnectException(
                $bind !== null
                    ? "Could not open a connection from {$bind}. Check that this server holds the RADIUS tunnel address."
                    : 'Could not open a connection to the router.',
                unreachable: true,
            );
        }

        try {
            for ($attempt = 0; $attempt < $attempts; $attempt++) {
                if (@fwrite($socket, $packet) !== strlen($packet)) {
                    throw new SessionDisconnectException('Could not send the disconnect request to the router.', unreachable: true);
                }

                $deadline = microtime(true) + $timeout;

                while (($remaining = $deadline - microtime(true)) > 0) {
                    $read = [$socket];
                    $write = $except = null;
                    $seconds = (int) floor($remaining);

                    $ready = @stream_select($read, $write, $except, $seconds, (int) (($remaining - $seconds) * 1_000_000));

                    if ($ready === false || $ready === 0) {
                        break;
                    }

                    $answer = @fread($socket, 4096);

                    if ($answer === false || $answer === '') {
                        throw new SessionDisconnectException('The router refused the disconnect connection.', unreachable: true);
                    }

                    $reply = RadiusPacket::disconnectReply($answer, $packet, $request->secret);

                    if ($reply !== null) {
                        return $reply;
                    }
                }
            }
        } finally {
            fclose($socket);
        }

        throw new SessionDisconnectException('The router did not answer the disconnect request.', unreachable: true);
    }

    private function bindAddress(): ?string
    {
        $bind = trim((string) config('sessions.disconnect.bind_address'));

        if ($bind === 'auto') {
            return null;
        }

        $bind = $bind !== '' ? $bind : TunnelRange::configured()->radiusAddress();

        if (filter_var($bind, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new SessionDisconnectException('The disconnect source address is invalid.');
        }

        return $bind;
    }
}
