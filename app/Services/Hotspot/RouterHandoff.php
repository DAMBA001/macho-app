<?php

namespace App\Services\Hotspot;

use App\Models\RouterConnection;
use App\Services\Network\Ipv4Network;
use App\Services\Network\NetworkException;

/**
 * Reads the values RouterOS passes on arrival and decides where
 * credentials may be sent.
 */
class RouterHandoff
{
    public const PARAMETERS = ['mac', 'ip', 'link-login-only'];

    /** The hotspot gateway: the first host of the second half of the service subnet. */
    public function gateway(RouterConnection $connection): ?string
    {
        $subnet = trim((string) $connection->service_subnet);

        if ($subnet === '') {
            return null;
        }

        try {
            $network = Ipv4Network::parse($subnet);
        } catch (NetworkException) {
            return null;
        }

        if ($network->prefix > 30) {
            return null;
        }

        return $network->half(1)->host(1);
    }

    /**
     * Return a login address rebuilt from the router's own gateway, or null
     * when the given address points anywhere else.
     */
    public function loginUrl(RouterConnection $connection, mixed $link): ?string
    {
        $gateway = $this->gateway($connection);

        if ($gateway === null || ! is_string($link) || strlen($link) > 255) {
            return null;
        }

        $pattern = '#^(https?)://'.preg_quote($gateway, '#').'(?::(\d{1,5}))?/login$#D';

        if (preg_match($pattern, $link, $matches) !== 1) {
            return null;
        }

        $scheme = $matches[1];
        $port = $matches[2] ?? '';

        if ($port !== '' && (int) $port !== ($scheme === 'https' ? 443 : 80)) {
            return null;
        }

        return $scheme.'://'.$gateway.'/login';
    }

    public function mac(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^[0-9A-Fa-f]{2}([:-]?[0-9A-Fa-f]{2}){5}$/D', $value) !== 1) {
            return null;
        }

        return implode(':', str_split(strtoupper(str_replace([':', '-'], '', $value)), 2));
    }

    public function ip(mixed $value): ?string
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : null;
    }
}
