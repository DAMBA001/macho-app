<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Security\PlatformMail;
use App\Services\Security\QrCode;
use App\Services\Security\SecurityAudit;
use App\Services\Security\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

class TwoFactorController extends Controller
{
    public function __construct(
        private readonly TwoFactorService $twoFactor,
        private readonly SecurityAudit $audit,
        private readonly PlatformMail $mail,
    ) {}

    public function show(Request $request, QrCode $qr): View
    {
        $user = $request->user();
        $settingUp = $user->two_factor_secret !== null && ! $user->hasTwoFactorEnabled();
        $uri = $settingUp ? $this->twoFactor->setupUri($user) : null;
        $svg = null;

        if ($uri) {
            try {
                $svg = $qr->svg($uri);
            } catch (InvalidArgumentException) {
                $svg = null;
            }
        }

        $codes = $request->session()->get('two_factor.recovery_codes');

        return view('auth.two-factor', [
            'user' => $user,
            'settingUp' => $settingUp,
            'setupUri' => $uri,
            'qrSvg' => $svg,
            'recoveryCodes' => $codes ? json_decode(Crypt::decryptString($codes), true) : [],
            'remainingCodes' => count($user->two_factor_recovery_codes ?? []),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (! $user->hasTwoFactorEnabled()) {
            $this->twoFactor->begin($user);
        }

        return redirect()->route('two-factor.show');
    }

    public function confirm(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user->hasTwoFactorEnabled() || $user->two_factor_secret === null) {
            return redirect()->route('two-factor.show');
        }

        $validated = $request->validate(['code' => ['required', 'string', 'max:16']]);

        if ($this->twoFactor->isLockedOut($user)) {
            throw ValidationException::withMessages(['code' => 'Too many incorrect codes. Please wait and try again.']);
        }

        $codes = $this->twoFactor->confirm($user, $validated['code']);

        if ($codes === null) {
            $this->twoFactor->recordFailure($user);

            throw ValidationException::withMessages(['code' => 'That code is not valid. Check your authenticator app and try again.']);
        }

        $this->twoFactor->clearFailures($user);
        $this->audit->record($user, 'auth.two_factor_enabled');
        $this->mail->notifySecurityChange($user, 'Two-factor authentication turned on', 'Two-factor authentication is now on for your account.');

        return $this->showCodes($codes, 'Two-factor authentication is on.');
    }

    public function regenerate(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->hasTwoFactorEnabled(), 404);

        $codes = $this->twoFactor->regenerateRecoveryCodes($user);
        $this->audit->record($user, 'auth.recovery_codes_regenerated');
        $this->mail->notifySecurityChange($user, 'New recovery codes created', 'New two-factor recovery codes were created for your account. The old codes no longer work.');

        return $this->showCodes($codes, 'New recovery codes created.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();
        $wasEnabled = $user->hasTwoFactorEnabled();

        $this->twoFactor->disable($user);

        if ($wasEnabled) {
            $this->audit->record($user, 'auth.two_factor_disabled');
            $this->mail->notifySecurityChange($user, 'Two-factor authentication turned off', 'Two-factor authentication was turned off for your account.');
        }

        return redirect()->route('two-factor.show')->with('status', $wasEnabled ? 'Two-factor authentication is off.' : 'Setup cancelled.');
    }

    private function showCodes(array $codes, string $status): RedirectResponse
    {
        return redirect()->route('two-factor.show')
            ->with('status', $status)
            ->with('two_factor.recovery_codes', Crypt::encryptString(json_encode($codes)));
    }
}
