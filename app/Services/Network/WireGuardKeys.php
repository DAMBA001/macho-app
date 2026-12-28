<?php

namespace App\Services\Network;

final class WireGuardKeys
{
    /** @return array{private: string, public: string} */
    public static function generate(): array
    {
        if (! function_exists('sodium_crypto_box_keypair')) {
            throw new NetworkException('The PHP sodium extension is required to create WireGuard keys.');
        }

        $pair = sodium_crypto_box_keypair();
        $private = sodium_crypto_box_secretkey($pair);
        $private[0] = chr(ord($private[0]) & 248);
        $private[31] = chr((ord($private[31]) & 127) | 64);

        return [
            'private' => base64_encode($private),
            'public' => base64_encode(sodium_crypto_scalarmult_base($private)),
        ];
    }

    public static function isValid(?string $key): bool
    {
        if ($key === null || ! preg_match('#^[A-Za-z0-9+/]{42}[AEIMQUYcgkosw048]=$#', $key)) {
            return false;
        }

        $decoded = base64_decode($key, true);

        return $decoded !== false && strlen($decoded) === 32;
    }

    public static function assertValid(?string $key): string
    {
        if (! self::isValid($key)) {
            throw new NetworkException('A WireGuard key is missing or invalid.');
        }

        return $key;
    }
}
