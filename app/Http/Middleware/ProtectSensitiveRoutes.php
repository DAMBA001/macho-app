<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies password re-confirmation to the routes listed in config/security.php
 * and adds the default security headers to web responses.
 */
class ProtectSensitiveRoutes
{
    public function __construct(private readonly RequirePasswordConfirmation $reconfirm) {}

    public function handle(Request $request, Closure $next): Response
    {
        $routes = config('security.reconfirm.routes', []);

        $response = $routes !== [] && $request->routeIs(...$routes)
            ? $this->reconfirm->handle($request, $next)
            : $next($request);

        foreach ((array) config('security.headers', []) as $name => $value) {
            if (filled($value) && ! $response->headers->has($name)) {
                $response->headers->set($name, (string) $value);
            }
        }

        return $response;
    }
}
