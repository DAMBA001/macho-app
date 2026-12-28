<?php

namespace App\Http\Middleware\Foundation;

use App\Models\User;
use App\Services\Foundation\ActionAuditRecorder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuditStaffActions
{
    public function __construct(private readonly ActionAuditRecorder $recorder) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route()?->getName();

        if ($route === null || ! isset(ActionAuditRecorder::ACTIONS[$route])) {
            return $next($request);
        }

        $actor = $request->user();

        if (! $actor instanceof User || $actor->account_id === null) {
            return $next($request);
        }

        $this->recorder->begin($route, $actor);

        try {
            $response = $next($request);
            $this->recorder->finish($request, $response);

            return $response;
        } finally {
            $this->recorder->end();
        }
    }
}
