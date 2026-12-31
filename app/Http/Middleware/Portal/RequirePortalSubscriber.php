<?php

namespace App\Http\Middleware\Portal;

use App\Services\Portal\PortalContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePortalSubscriber
{
    public function handle(Request $request, Closure $next): Response
    {
        $portal = PortalContext::of($request);

        if ($portal->guest() !== null) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Please sign in again.'], 401);
        }

        return redirect()->to($portal->url('login'));
    }
}
