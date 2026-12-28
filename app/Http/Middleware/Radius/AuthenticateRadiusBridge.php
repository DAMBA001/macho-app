<?php

namespace App\Http\Middleware\Radius;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateRadiusBridge
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('radius.bridge.secret');

        if ($secret === '') {
            return response()->json(['message' => 'The RADIUS bridge is not configured.'], 503);
        }

        $allowed = (array) config('radius.bridge.allowed_ips', []);

        if ($allowed !== [] && ! IpUtils::checkIp((string) $request->ip(), $allowed)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $limiter = 'radius-bridge:'.$request->ip();
        $limit = max(1, (int) config('radius.bridge.failed_attempts_per_minute', 30));

        if (RateLimiter::tooManyAttempts($limiter, $limit)) {
            return response()->json(['message' => 'Too many attempts.'], 429);
        }

        $given = (string) ($request->bearerToken() ?? $request->getPassword());

        if (! hash_equals(hash('sha256', $secret), hash('sha256', $given))) {
            RateLimiter::hit($limiter, 60);

            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
