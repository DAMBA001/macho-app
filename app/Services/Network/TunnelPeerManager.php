<?php

namespace App\Services\Network;

/**
 * Manages router peers on the server side of the WireGuard tunnel.
 */
interface TunnelPeerManager
{
    public function serverPublicKey(): string;

    public function addPeer(string $publicKey, string $tunnelIp): void;

    public function removePeer(string $publicKey): void;

    /**
     * Latest handshake time of each peer, as Unix timestamps keyed by public key.
     *
     * @return array<string, int>
     */
    public function handshakes(): array;
}
