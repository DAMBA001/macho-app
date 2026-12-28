<?php

namespace App\Services\Network;

/**
 * In-memory peer manager for tests and local development.
 */
class FakeTunnelPeerManager implements TunnelPeerManager
{
    /** @var array<string, string> */
    public array $peers = [];

    /** @var array<string, int> */
    public array $handshakeTimes = [];

    public bool $failing = false;

    public function serverPublicKey(): string
    {
        $configured = config('network.wireguard.public_key');

        return filled($configured)
            ? WireGuardKeys::assertValid((string) $configured)
            : base64_encode(hash('sha256', 'fake-wireguard-server', true));
    }

    public function addPeer(string $publicKey, string $tunnelIp): void
    {
        $this->guard();
        WireGuardKeys::assertValid($publicKey);

        $this->peers = array_filter($this->peers, fn (string $ip) => $ip !== $tunnelIp);
        $this->peers[$publicKey] = $tunnelIp;
    }

    public function removePeer(string $publicKey): void
    {
        $this->guard();
        unset($this->peers[$publicKey], $this->handshakeTimes[$publicKey]);
    }

    public function handshakes(): array
    {
        $this->guard();

        return $this->handshakeTimes;
    }

    private function guard(): void
    {
        if ($this->failing) {
            throw new NetworkException('The tunnel server could not be updated. Try again shortly.');
        }
    }
}
