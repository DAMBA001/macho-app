<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies password re-confirmation to the routes listed in config/security.php.
 */
class ProtectSensitiveRoutes
{
    public function __construct(private readonly RequirePasswordConfirmation $reconfirm) {}

    public function handle(Request $request, Closure $next): Response
    {
        $routes = config('security.reconfirm.routes', []);

        if ($routes !== [] && $request->routeIs(...$routes)) {
            return $this->reconfirm->handle($request, $next);
        }

        return $next($request);
    }
}
