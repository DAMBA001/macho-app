<?php

namespace App\Services\Network;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Drives the server's WireGuard interface through the wg command.
 */
class CommandTunnelPeerManager implements TunnelPeerManager
{
    public function serverPublicKey(): string
    {
        $configured = config('network.wireguard.public_key');

        if (filled($configured)) {
            return WireGuardKeys::assertValid((string) $configured);
        }

        return WireGuardKeys::assertValid(trim($this->run(['show', $this->interface(), 'public-key'])));
    }

    public function addPeer(string $publicKey, string $tunnelIp): void
    {
        WireGuardKeys::assertValid($publicKey);

        if (filter_var($tunnelIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new NetworkException('The tunnel address is invalid.');
        }

        $this->run(['set', $this->interface(), 'peer', $publicKey, 'allowed-ips', $tunnelIp.'/32']);
    }

    public function removePeer(string $publicKey): void
    {
        WireGuardKeys::assertValid($publicKey);

        $this->run(['set', $this->interface(), 'peer', $publicKey, 'remove']);
    }

    public function handshakes(): array
    {
        $handshakes = [];

        foreach (preg_split('/\R/', trim($this->run(['show', $this->interface(), 'latest-handshakes']))) ?: [] as $line) {
            $parts = preg_split('/\s+/', trim($line)) ?: [];

            if (count($parts) === 2 && WireGuardKeys::isValid($parts[0]) && ctype_digit($parts[1])) {
                $handshakes[$parts[0]] = (int) $parts[1];
            }
        }

        return $handshakes;
    }

    private function interface(): string
    {
        $interface = (string) config('network.wireguard.interface');

        if (! preg_match('/^[A-Za-z0-9_=+.-]{1,15}$/', $interface)) {
            throw new NetworkException('The WireGuard interface name is invalid.');
        }

        return $interface;
    }

    /** @param list<string> $arguments */
    private function run(array $arguments): string
    {
        $command = preg_split('/\s+/', trim((string) config('network.wireguard.command')), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($command === []) {
            throw new NetworkException('The WireGuard command is not configured.');
        }

        try {
            $result = Process::timeout(max(1, (int) config('network.wireguard.timeout', 10)))
                ->run([...$command, ...$arguments]);
        } catch (Throwable $exception) {
            Log::warning('WireGuard command could not run.', ['error' => $exception->getMessage()]);

            throw new NetworkException('The tunnel server could not be updated. Try again shortly.');
        }

        if ($result->failed()) {
            Log::warning('WireGuard command failed.', [
                'exit_code' => $result->exitCode(),
                'error' => mb_substr($result->errorOutput(), 0, 500),
            ]);

            throw new NetworkException('The tunnel server could not be updated. Try again shortly.');
        }

        return $result->output();
    }
}
