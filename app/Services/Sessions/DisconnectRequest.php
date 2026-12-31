<?php

namespace App\Services\Sessions;

final readonly class DisconnectRequest
{
    /**
     * @param  array<int, string>  $attributes  RADIUS attribute type => raw value
     */
    public function __construct(
        public string $host,
        public int $port,
        #[\SensitiveParameter] public string $secret,
        public array $attributes,
        public int $sessionId,
    ) {}

    public function __debugInfo(): array
    {
        return [
            'host' => $this->host,
            'port' => $this->port,
            'secret' => '[redacted]',
            'attributes' => $this->attributes,
            'sessionId' => $this->sessionId,
        ];
    }
}
