<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\Security\PlatformMail;
use App\Services\Security\SecurityAudit;
use App\Services\Security\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TwoFactorChallengeController extends Controller
{
    public const SESSION_KEY = 'two_factor.pending';

    public function __construct(private readonly TwoFactorService $twoFactor) {}

    public function create(Request $request): View|RedirectResponse
    {
        $user = $this->pendingUser($request);

        if (! $user) {
            return redirect()->route('login');
        }

        if ($this->twoFactor->isLockedOut($user)) {
            return $this->lockedOut($request, $user);
        }

        return view('auth.two-factor-challenge');
    }

    public function store(Request $request, SecurityAudit $audit, PlatformMail $mail): RedirectResponse
    {
        $user = $this->pendingUser($request);

        if (! $user) {
            return redirect()->route('login')->withErrors(['email' => 'Your sign-in expired. Please log in again.']);
        }

        if ($this->twoFactor->isLockedOut($user)) {
            return $this->lockedOut($request, $user);
        }

        $validated = $request->validate([
            'code' => ['nullable', 'required_without:recovery_code', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'required_without:code', 'string', 'max:64'],
        ]);

        $recovery = filled($validated['recovery_code'] ?? null);
        $field = $recovery ? 'recovery_code' : 'code';
        $passed = $recovery
            ? $this->twoFactor->useRecoveryCode($user, $validated['recovery_code'])
            : $this->twoFactor->verifyCode($user, $validated['code']);

        if (! $passed) {
            $this->twoFactor->recordFailure($user);

            if ($this->twoFactor->isLockedOut($user)) {
                $audit->record($user, 'auth.two_factor_locked');

                return $this->lockedOut($request, $user);
            }

            throw ValidationException::withMessages([
                $field => $recovery ? 'That recovery code is not valid.' : 'That code is not valid.',
            ]);
        }

        $this->twoFactor->clearFailures($user);
        $pending = $request->session()->pull(self::SESSION_KEY);

        AuthenticatedSessionController::completeLogin($request, $user, (bool) $pending['remember']);

        if ($recovery) {
            $remaining = count($user->two_factor_recovery_codes ?? []);
            $audit->record($user, 'auth.recovery_code_used', ['remaining' => $remaining]);
            $mail->notifySecurityChange($user, 'A recovery code was used', "A two-factor recovery code was used to sign in to your account. {$remaining} codes remain.");
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->session()->forget(self::SESSION_KEY);

        return redirect()->route('login');
    }

    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::SESSION_KEY);

        if (! is_array($pending)) {
            return null;
        }

        $user = User::query()->find($pending['id'] ?? null);

        if (! $user
            || ($pending['expires_at'] ?? 0) < now()->getTimestamp()
            || ! hash_equals((string) ($pending['fingerprint'] ?? ''), hash('sha256', $user->getAuthPassword()))
            || ! $user->hasTwoFactorEnabled()
            || ! LoginRequest::maySignIn($user)) {
            $request->session()->forget(self::SESSION_KEY);

            return null;
        }

        return $user;
    }

    private function lockedOut(Request $request, User $user): RedirectResponse
    {
        $request->session()->forget(self::SESSION_KEY);
        $minutes = max(1, (int) ceil($this->twoFactor->lockoutRemaining($user) / 60));

        return redirect()->route('login')->withErrors([
            'email' => "Too many incorrect verification codes. Try again in {$minutes} minute(s).",
        ]);
    }
}
