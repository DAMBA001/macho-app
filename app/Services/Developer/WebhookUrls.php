<?php

namespace App\Services\Developer;

use Symfony\Component\HttpFoundation\IpUtils;

/** Accepts only HTTPS URLs whose host resolves to public addresses. */
class WebhookUrls
{
    private const BLOCKED_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
        '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.31.196.0/24', '192.52.193.0/24',
        '192.88.99.0/24', '192.168.0.0/16', '192.175.48.0/24', '198.18.0.0/15', '198.51.100.0/24',
        '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    private const BLOCKED_V6 = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

    private const BLOCKED_SUFFIXES = [
        'localhost', 'local', 'localdomain', 'internal', 'intranet', 'lan', 'home', 'corp',
        'home.arpa', 'arpa', 'test', 'invalid', 'example', 'onion', 'alt',
    ];

    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * @return array{url: string, host: string, port: int, address: string, literal: bool}
     *
     * @throws WebhookUrlException
     */
    public function check(string $url): array
    {
        $url = trim($url);

        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7F\\\\]/', $url) || ! mb_check_encoding($url, 'ASCII')) {
            throw new WebhookUrlException('Enter a valid HTTPS URL.');
        }

        if (! str_starts_with(strtolower($url), 'https://')) {
            throw new WebhookUrlException('Webhook URLs must start with https://.');
        }

        $parts = parse_url($url);

        if ($parts === false || empty($parts['host']) || strtolower($parts['scheme'] ?? '') !== 'https') {
            throw new WebhookUrlException('Enter a valid HTTPS URL.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new WebhookUrlException('Webhook URLs cannot contain a username or password.');
        }

        $port = (int) ($parts['port'] ?? 443);
        $ports = array_map('intval', (array) config('developer.webhooks.allowed_ports', [443]));

        if (! in_array($port, $ports, true)) {
            throw new WebhookUrlException('Webhook URLs must use port '.implode(' or ', $ports).'.');
        }

        $host = strtolower($parts['host']);
        $bare = trim($host, '[]');
        $literal = filter_var($bare, FILTER_VALIDATE_IP) !== false;

        if ($literal) {
            $addresses = [$bare];
        } else {
            $this->checkHostname($host);
            $addresses = $this->resolver->resolve($host);

            if ($addresses === []) {
                throw new WebhookUrlException('The webhook host could not be resolved.', true);
            }
        }

        foreach ($addresses as $address) {
            if (! self::isPublic($address)) {
                throw new WebhookUrlException('Webhook URLs must point to a public internet address.');
            }
        }

        $address = $this->preferred($addresses);
        $path = $parts['path'] ?? '/';
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';
        $authority = $host.($port === 443 ? '' : ':'.$port);

        return [
            'url' => 'https://'.$authority.($path === '' ? '/' : $path).$query,
            'host' => $host,
            'port' => $port,
            'address' => $address,
            'literal' => $literal,
        ];
    }

    public static function isPublic(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return ! IpUtils::checkIp($address, self::BLOCKED_V4);
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return IpUtils::checkIp($address, '2000::/3') && ! IpUtils::checkIp($address, self::BLOCKED_V6);
        }

        return false;
    }

    private function checkHostname(string $host): void
    {
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

        if (strlen($host) > 253 || ! preg_match("/^(?:{$label}\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/D", $host)) {
            throw new WebhookUrlException('Enter a webhook URL with a public domain name.');
        }

        foreach (self::BLOCKED_SUFFIXES as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                throw new WebhookUrlException('Webhook URLs must point to a public internet address.');
            }
        }
    }

    /** @param  list<string>  $addresses */
    private function preferred(array $addresses): string
    {
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $address;
            }
        }

        return $addresses[0];
    }
}
