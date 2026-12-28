<?php

namespace App\Services\Security;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PasswordConfirmation
{
    public const SESSION_KEY = 'auth.password_confirmed_at';

    public function isConfirmed(Request $request): bool
    {
        $confirmedAt = (int) $request->session()->get(self::SESSION_KEY, 0);

        return $confirmedAt > 0 && now()->getTimestamp() - $confirmedAt <= (int) config('security.reconfirm.timeout');
    }

    public function confirm(Request $request): void
    {
        $request->session()->put(self::SESSION_KEY, now()->getTimestamp());
    }

    public function challenge(Request $request): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => 'Password confirmation required.'], 423);
        }

        $request->session()->put('auth.reconfirm_action', ! $request->isMethod('GET'));

        return redirect()->guest(route('password.confirm'));
    }
}
