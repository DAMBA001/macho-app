<?php

namespace App\Services\Network;

/**
 * Opens the TCP stream used by the RouterOS API client.
 */
class RouterOsApiSocket
{
    /** @return resource */
    public function open(string $host, int $port, int $connectTimeout, int $timeout)
    {
        $stream = @stream_socket_client("tcp://{$host}:{$port}", $code, $message, $connectTimeout);

        if ($stream === false) {
            throw new NetworkException('The router could not be reached over the tunnel.');
        }

        stream_set_timeout($stream, $timeout);

        return $stream;
    }
}
