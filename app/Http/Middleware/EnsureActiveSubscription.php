<?php

namespace App\Http\Middleware;

use App\Services\PlanLimitService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveSubscription
{
    public function __construct(private readonly PlanLimitService $plans) {}

    public function handle(Request $request, Closure $next): Response
    {
        $account = $request->user()?->account;

        if (! $account || $request->routeIs('billing.*') || $this->plans->hasAccess($account)) {
            return $next($request);
        }

        $message = $this->plans->accessMessage($account);

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        return response()->view('billing.unavailable', [
            'title' => 'Subscription required',
            'message' => $message,
            'locked' => true,
        ], 403);
    }
}
