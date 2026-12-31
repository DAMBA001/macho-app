<?php

namespace App\Http\Middleware\Platform;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hides the platform admin console from everyone except active platform admins.
 */
class EnsurePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->is_platform_admin === true && $user->isActiveStaff(), 404);

        return $next($request);
    }
}
