<?php

namespace App\Services\Hotspot;

use App\Models\Account;
use App\Models\MikrotikDevice;

/** The public address customers use to reach the captive portal. */
class PortalAddress
{
    public function base(): string
    {
        $configured = trim((string) config('hotspot.portal_url'));
        $base = $configured !== '' ? $configured : (string) config('app.url');

        return rtrim($base, '/');
    }

    public function host(): ?string
    {
        $parts = parse_url($this->base());

        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower($parts['host'] ?? '');

        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $host) === 1 ? $host : null;
    }

    public function port(): int
    {
        $parts = parse_url($this->base()) ?: [];

        return (int) ($parts['port'] ?? (strtolower($parts['scheme'] ?? '') === 'https' ? 443 : 80));
    }

    public function for(Account $account, MikrotikDevice $router): string
    {
        return $this->base().route('captive.show', ['slug' => $account->slug, 'router' => $router->getKey()], false);
    }

    /**
     * The RouterOS login.html that forwards customers to this router's portal.
     */
    public function loginPage(Account $account, MikrotikDevice $router): string
    {
        $url = htmlspecialchars($this->for($account, $router), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $name = htmlspecialchars($account->displayName(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // RouterOS expands $(...) in this file, so keep that sequence out of the brand name.
        $name = str_replace('$', '&#36;', $name);

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="pragma" content="no-cache">
<meta http-equiv="expires" content="-1">
<title>{$name}</title>
</head>
<body style="font-family: sans-serif; text-align: center; padding: 2rem;">
<form id="portal" method="get" action="{$url}">
<input type="hidden" name="mac" value="\$(mac)">
<input type="hidden" name="ip" value="\$(ip)">
<input type="hidden" name="link-login-only" value="\$(link-login-only)">
\$(if error)<input type="hidden" name="router-error" value="1">\$(endif)
<p>Opening {$name}&hellip;</p>
<button type="submit">Continue</button>
</form>
<script>document.getElementById('portal').submit();</script>
</body>
</html>

HTML;
    }
}
