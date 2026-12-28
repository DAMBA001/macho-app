<?php

namespace App\Http\Middleware\Hotspot;

use App\Models\Subscriber;
use App\Services\Hotspot\CaptivePortal;
use App\Services\Hotspot\HotspotPhone;
use App\Services\Hotspot\PortalTheme;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/** Limits login, voucher and purchase attempts per IP, phone number and identifier. */
class ThrottleCaptiveAttempts
{
    public function __construct(
        private readonly HotspotPhone $phones,
        private readonly PortalTheme $theme,
    ) {}

    public function handle(Request $request, Closure $next, string $action): Response
    {
        $portal = CaptivePortal::of($request);
        $limits = (array) config('hotspot.limits.'.$action, []);
        $scope = 'hotspot:'.$action.':'.$portal->account->getKey().':';

        $buckets = [];
        $add = function (string $kind, ?string $value) use (&$buckets, $limits, $scope): void {
            $max = (int) ($limits['per_'.$kind] ?? 0);

            if ($value !== null && $value !== '' && $max > 0) {
                $buckets[$scope.$kind.':'.hash('sha256', $value)] = $max;
            }
        };

        $add('ip', (string) $request->ip());

        $country = $portal->account->country_code;
        $identifier = $this->input($request, $action === 'voucher' ? 'code' : 'username');

        if ($action === 'purchase') {
            $phone = $this->input($request, 'phone');
            $add('phone', $this->phones->tryNormalize($phone, $country) ?? (preg_replace('/\D/', '', $phone) ?: null));
        } else {
            $normalized = mb_strtolower($identifier);
            $add('identifier', $action === 'voucher' ? (string) preg_replace('/\s+/u', '', $normalized) : $normalized);

            if ($action === 'login' && $identifier !== '') {
                $add('phone', $this->loginPhone($portal, $identifier) ?? $this->phones->tryNormalize($identifier, $country));
            }
        }

        foreach ($buckets as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return $this->refuse($request, $portal, max(1, RateLimiter::availableIn($key)));
            }
        }

        foreach (array_keys($buckets) as $key) {
            RateLimiter::hit($key, 60);
        }

        return $next($request);
    }

    private function loginPhone(CaptivePortal $portal, string $username): ?string
    {
        $phone = Subscriber::query()
            ->where('account_id', $portal->account->getKey())
            ->where('username', $username)
            ->value('phone');

        return is_string($phone) && $phone !== '' ? $phone : null;
    }

    private function input(Request $request, string $key): string
    {
        $value = $request->input($key);

        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            return '';
        }

        return mb_substr(trim($value), 0, 128);
    }

    private function refuse(Request $request, CaptivePortal $portal, int $seconds): Response
    {
        $message = "Too many attempts. Please wait {$seconds} seconds and try again.";

        $response = $request->expectsJson()
            ? response()->json(['message' => $message], 429)
            : response()->view('hotspot.portal.message', [
                'theme' => $this->theme->for($portal->account),
                'logoUrl' => $portal->url('captive.logo'),
                'heading' => 'Please wait',
                'message' => $message,
                'backUrl' => $portal->url('captive.show'),
            ], 429);

        $response->headers->set('Retry-After', (string) $seconds);

        return $response;
    }
}
