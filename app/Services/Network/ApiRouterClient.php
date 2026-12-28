<?php

namespace App\Services\Network;

use App\Models\RouterConnection;

/**
 * Runs commands through the RouterOS API inside the WireGuard tunnel.
 */
class ApiRouterClient extends GuardedRouterClient
{
    private const MAX_WORD = 1_048_576;

    public function __construct(
        TunnelAddressAllocator $addresses,
        private readonly RouterOsApiSocket $socket,
    ) {
        parent::__construct($addresses);
    }

    protected function send(RouterConnection $connection, string $host, string $path, array $arguments): array
    {
        $port = (int) $connection->api_port;

        if ($port < 1 || $port > 65535) {
            throw new NetworkException('The router API port is invalid.');
        }

        $stream = $this->socket->open(
            $host,
            $port,
            max(1, (int) config('network.client.connect_timeout', 5)),
            max(1, (int) config('network.client.timeout', 15)),
        );

        try {
            try {
                $this->exchange($stream, [
                    '/login',
                    '=name='.$connection->api_username,
                    '=password='.$connection->api_password,
                ]);
            } catch (NetworkException) {
                throw new NetworkException('The router refused the management login.');
            }

            $words = [$path];

            foreach ($arguments as $name => $value) {
                if (is_bool($value)) {
                    $value = $value ? 'yes' : 'no';
                }

                $words[] = (str_starts_with($name, '?') ? '' : '=').$name.'='.$value;
            }

            return $this->exchange($stream, $words);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  resource  $stream
     * @param  list<string>  $words
     * @return list<array<string, string>>
     */
    private function exchange($stream, array $words): array
    {
        $payload = '';

        foreach ($words as $word) {
            $payload .= self::encodeLength(strlen($word)).$word;
        }

        $payload .= "\0";

        while ($payload !== '') {
            $written = @fwrite($stream, $payload);

            if ($written === false || $written === 0) {
                throw new NetworkException('The router connection was lost.');
            }

            $payload = substr($payload, $written);
        }

        $rows = [];
        $trap = null;
        $maxRows = max(1, (int) config('network.client.max_rows', 5000));

        while (true) {
            $reply = $this->readSentence($stream);
            $type = array_shift($reply);
            $attributes = [];

            foreach ($reply as $word) {
                if (str_starts_with($word, '=')) {
                    [$key, $value] = array_pad(explode('=', substr($word, 1), 2), 2, '');
                    $attributes[$key] = $value;
                }
            }

            switch ($type) {
                case '!re':
                    if (count($rows) >= $maxRows) {
                        throw new NetworkException('The router returned too many rows.');
                    }
                    $rows[] = $attributes;
                    break;
                case '!trap':
                    $trap = $attributes['message'] ?? 'unknown error';
                    break;
                case '!done':
                    if ($trap !== null) {
                        throw new NetworkException('The router rejected the command: '.mb_substr($trap, 0, 200));
                    }
                    if (isset($attributes['ret'])) {
                        $rows[] = $attributes;
                    }

                    return $rows;
                case '!empty':
                    break;
                default:
                    throw new NetworkException('The router closed the connection.');
            }
        }
    }

    /**
     * @param  resource  $stream
     * @return list<string>
     */
    private function readSentence($stream): array
    {
        $words = [];

        while (($length = $this->readLength($stream)) > 0) {
            if ($length > self::MAX_WORD) {
                throw new NetworkException('The router sent an invalid reply.');
            }

            $words[] = $this->read($stream, $length);
        }

        if ($words === []) {
            throw new NetworkException('The router sent an invalid reply.');
        }

        return $words;
    }

    /** @param resource $stream */
    private function readLength($stream): int
    {
        $first = ord($this->read($stream, 1));

        if ($first < 0x80) {
            return $first;
        }

        if (($first & 0xC0) === 0x80) {
            return (($first & 0x3F) << 8) | ord($this->read($stream, 1));
        }

        if (($first & 0xE0) === 0xC0) {
            return (($first & 0x1F) << 16) | unpack('n', $this->read($stream, 2))[1];
        }

        if (($first & 0xF0) === 0xE0) {
            return (($first & 0x0F) << 24) | unpack('N', "\0".$this->read($stream, 3))[1];
        }

        if ($first === 0xF0) {
            return unpack('N', $this->read($stream, 4))[1];
        }

        throw new NetworkException('The router sent an invalid reply.');
    }

    /** @param resource $stream */
    private function read($stream, int $length): string
    {
        $buffer = '';

        while (strlen($buffer) < $length) {
            $chunk = @fread($stream, $length - strlen($buffer));

            if ($chunk === false || $chunk === '') {
                throw new NetworkException('The router did not answer in time.');
            }

            $buffer .= $chunk;
        }

        return $buffer;
    }

    public static function encodeLength(int $length): string
    {
        return match (true) {
            $length < 0x80 => chr($length),
            $length < 0x4000 => pack('n', $length | 0x8000),
            $length < 0x200000 => substr(pack('N', $length | 0xC00000), 1),
            $length < 0x10000000 => pack('N', $length | 0xE0000000),
            default => "\xF0".pack('N', $length),
        };
    }
}
