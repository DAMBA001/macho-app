<?php

namespace App\Http\Middleware;

use App\Services\PlanLimitService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePlanFeature
{
    private const LABELS = [
        'alerts' => ['Alerts', 'Growth ISP'],
        'reports' => ['Reports', 'Pro ISP'],
        'continuous_monitoring' => ['Continuous monitoring', 'Growth ISP'],
    ];

    public function __construct(private readonly PlanLimitService $plans) {}

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if ($this->plans->allows($request->user()?->account, $feature)) {
            return $next($request);
        }

        [$label, $plan] = self::LABELS[$feature] ?? ['This feature', 'a higher plan'];
        $message = "{$label} are not included in your current plan. Upgrade to {$plan} to use them.";

        if ($feature === 'continuous_monitoring') {
            $message = "{$label} is not included in your current plan. Upgrade to {$plan} to use it.";
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        return response()->view('billing.unavailable', [
            'title' => "{$label} need an upgrade",
            'message' => $message,
            'locked' => false,
        ], 403);
    }
}
