<?php

namespace App\Services\Developer;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;

/** Carries a newly created secret to the next page view, encrypted in the session. */
class OneTimeSecret
{
    private const KEY = 'developer.one_time_secret';

    public static function flash(RedirectResponse $response, string $kind, int $id, string $secret): RedirectResponse
    {
        return $response->with(self::KEY, [
            'kind' => $kind,
            'id' => $id,
            'value' => Crypt::encryptString($secret),
        ]);
    }

    /** @return array{kind: string, id: int, value: string}|null */
    public static function pull(Request $request, string $kind, ?int $id = null): ?array
    {
        $flash = $request->session()->get(self::KEY);

        if (! is_array($flash) || ($flash['kind'] ?? null) !== $kind || ($id !== null && ($flash['id'] ?? null) !== $id)) {
            return null;
        }

        $request->session()->forget(self::KEY);

        try {
            return ['kind' => $kind, 'id' => (int) $flash['id'], 'value' => Crypt::decryptString((string) $flash['value'])];
        } catch (DecryptException) {
            return null;
        }
    }

    public static function protect(Response $response, ?array $secret): Response
    {
        if ($secret !== null) {
            $response->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
        }

        return $response;
    }
}
