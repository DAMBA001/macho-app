<?php

namespace App\Services\Security;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class TwoFactorService
{
    public function __construct(private readonly Totp $totp) {}

    public function begin(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => $this->totp->generateSecret(),
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
    }

    public function setupUri(User $user): string
    {
        return $this->totp->uri((string) config('security.two_factor.issuer'), $user->email, $user->two_factor_secret);
    }

    /**
     * @return list<string>|null Plain recovery codes, or null when the code is wrong.
     */
    public function confirm(User $user, string $code): ?array
    {
        if (! $user->two_factor_secret || $user->hasTwoFactorEnabled() || ! $this->verifyCode($user, $code)) {
            return null;
        }

        $user->two_factor_confirmed_at = now();

        return $this->regenerateRecoveryCodes($user);
    }

    /**
     * @return list<string>
     */
    public function regenerateRecoveryCodes(User $user): array
    {
        $codes = [];
        for ($i = 0; $i < config('security.two_factor.recovery_codes'); $i++) {
            $codes[] = Str::lower(Str::random(5).'-'.Str::random(5));
        }

        $user->forceFill([
            'two_factor_recovery_codes' => array_map($this->hashRecoveryCode(...), $codes),
        ])->save();

        return $codes;
    }

    public function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
    }

    public function verifyCode(User $user, string $code): bool
    {
        $secret = $user->two_factor_secret;
        $step = $secret ? $this->totp->match($secret, $code) : null;

        if ($step === null) {
            return false;
        }

        // Each time step is accepted once, and never an older one after a newer one.
        $key = 'two-factor:used:'.$user->getKey().':'.hash('sha256', $secret);
        $ttl = Totp::PERIOD * 4;

        if (Cache::has($key.':'.($step + 1)) || Cache::has($key.':'.($step + 2))) {
            return false;
        }

        return Cache::add($key.':'.$step, true, $ttl);
    }

    public function useRecoveryCode(User $user, string $code): bool
    {
        $hash = $this->hashRecoveryCode($code);

        return DB::transaction(function () use ($user, $hash) {
            $locked = User::query()->lockForUpdate()->find($user->getKey());

            if (! $locked?->hasTwoFactorEnabled()) {
                return false;
            }

            $codes = $locked->two_factor_recovery_codes ?? [];

            foreach ($codes as $index => $stored) {
                if (hash_equals((string) $stored, $hash)) {
                    unset($codes[$index]);
                    $locked->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();
                    $user->setRawAttributes($locked->getAttributes(), true);

                    return true;
                }
            }

            return false;
        });
    }

    public function isLockedOut(User $user): bool
    {
        return RateLimiter::tooManyAttempts($this->lockoutKey($user), config('security.two_factor.max_attempts'));
    }

    public function lockoutRemaining(User $user): int
    {
        return RateLimiter::availableIn($this->lockoutKey($user));
    }

    public function recordFailure(User $user): void
    {
        RateLimiter::hit($this->lockoutKey($user), config('security.two_factor.lockout_seconds'));
    }

    public function clearFailures(User $user): void
    {
        RateLimiter::clear($this->lockoutKey($user));
    }

    private function lockoutKey(User $user): string
    {
        return 'two-factor:failures:'.$user->getKey();
    }

    private function hashRecoveryCode(string $code): string
    {
        $normalized = preg_replace('/[^a-z0-9]/', '', Str::lower($code));

        return hash_hmac('sha256', $normalized, (string) config('app.key'));
    }
}
