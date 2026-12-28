<?php

namespace App\Services\Hotspot;

use Illuminate\Http\Request;

/**
 * Keeps each browser's router handoff, purchases and logins in its own
 * session, so another browser cannot open them.
 */
class PortalSession
{
    public function __construct(private readonly RouterHandoff $handoff) {}

    public function capture(Request $request, CaptivePortal $portal): void
    {
        $query = $request->query();

        if (array_intersect(RouterHandoff::PARAMETERS, array_keys($query)) === []) {
            return;
        }

        $request->session()->put($portal->key().'.handoff', [
            'mac' => $this->handoff->mac($query['mac'] ?? null),
            'ip' => $this->handoff->ip($query['ip'] ?? null),
            'login' => $this->handoff->loginUrl($portal->connection, $query['link-login-only'] ?? null),
        ]);
    }

    /** @return array{mac: ?string, ip: ?string, login: ?string} */
    public function handoff(Request $request, CaptivePortal $portal): array
    {
        $stored = (array) $request->session()->get($portal->key().'.handoff', []);

        return [
            'mac' => $this->handoff->mac($stored['mac'] ?? null),
            'ip' => $this->handoff->ip($stored['ip'] ?? null),
            // Checked again in case the router's subnet changed.
            'login' => $this->handoff->loginUrl($portal->connection, $stored['login'] ?? null),
        ];
    }

    /** @param  array<string, mixed>  $entry */
    public function remember(Request $request, CaptivePortal $portal, string $kind, array $entry): string
    {
        $key = $portal->key().'.'.$kind;
        $entries = (array) $request->session()->get($key, []);
        $id = bin2hex(random_bytes(16));
        $entries[$id] = $entry;

        $limit = max(1, (int) config('hotspot.session_entries', 10));
        $request->session()->put($key, array_slice($entries, -$limit, null, true));

        return $id;
    }

    /** @return array<string, mixed>|null */
    public function recall(Request $request, CaptivePortal $portal, string $kind, string $id): ?array
    {
        $entry = ((array) $request->session()->get($portal->key().'.'.$kind, []))[$id] ?? null;

        return is_array($entry) ? $entry : null;
    }

    /** @return array{0: string, 1: array<string, mixed>}|null */
    public function latest(Request $request, CaptivePortal $portal, string $kind): ?array
    {
        $entries = (array) $request->session()->get($portal->key().'.'.$kind, []);
        $id = array_key_last($entries);

        return $id === null || ! is_array($entries[$id]) ? null : [(string) $id, $entries[$id]];
    }
}
