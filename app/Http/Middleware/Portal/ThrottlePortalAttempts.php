<?php

namespace App\Http\Middleware\Portal;

use App\Services\Portal\PortalContext;
use App\Services\Portal\PortalInput;
use App\Services\Subscribers\PhoneNumber;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/** Limits portal attempts per IP, subscriber and identifier. */
class ThrottlePortalAttempts
{
    public function __construct(private readonly PhoneNumber $phones) {}

    public function handle(Request $request, Closure $next, string $action): Response
    {
        $portal = PortalContext::of($request);
        $limits = (array) config('portal.limits.'.$action, []);
        $scope = 'portal:'.$action.':'.$portal->account->getKey().':';

        $buckets = [];
        $add = function (string $kind, ?string $value) use (&$buckets, $limits, $scope): void {
            $max = (int) ($limits['per_'.$kind] ?? 0);

            if ($value !== null && $value !== '' && $max > 0) {
                $buckets[$scope.$kind.':'.hash('sha256', $value)] = $max;
            }
        };

        $add('ip', (string) $request->ip());
        $add('subscriber', $portal->guest() === null ? null : (string) $portal->guest()->getKey());
        $add('identifier', $this->identifier($request, $portal, $action));

        foreach ($buckets as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return $this->refuse($request, $portal, max(1, RateLimiter::availableIn($key)));
            }
        }

        $decay = max(1, (int) ($limits['decay'] ?? 60));

        foreach (array_keys($buckets) as $key) {
            RateLimiter::hit($key, $decay);
        }

        return $next($request);
    }

    private function identifier(Request $request, PortalContext $portal, string $action): ?string
    {
        return match ($action) {
            'login' => mb_strtolower($this->input($request, 'username')),
            'voucher' => (string) preg_replace('/\s+/u', '', strtoupper($this->input($request, 'code'))),
            'payment' => $this->phone($portal, $this->input($request, 'payer_phone')),
            default => null,
        };
    }

    private function phone(PortalContext $portal, string $phone): ?string
    {
        if ($phone === '') {
            return $portal->guest()?->phone;
        }

        try {
            return $this->phones->toE164($phone, $portal->account->country_code);
        } catch (InvalidArgumentException) {
            return preg_replace('/\D/', '', $phone) ?: null;
        }
    }

    private function input(Request $request, string $key): string
    {
        return mb_substr(trim(PortalInput::clean($request->input($key)) ?? ''), 0, 128);
    }

    private function refuse(Request $request, PortalContext $portal, int $seconds): Response
    {
        $wait = $seconds > 90 ? (int) ceil($seconds / 60).' minutes' : $seconds.' seconds';
        $message = "Too many attempts. Please wait {$wait} and try again.";

        $response = $request->expectsJson()
            ? response()->json(['message' => $message], 429)
            : response()->view('portal.message', [
                'heading' => 'Please wait',
                'message' => $message,
                'backUrl' => $portal->url($portal->guest() === null ? 'login' : 'home'),
            ], 429);

        $response->headers->set('Retry-After', (string) $seconds);

        return $response;
    }
}
