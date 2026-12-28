<?php

namespace App\Http\Middleware\Foundation;

use App\Http\Controllers\AccessPointController;
use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\ChainController;
use App\Http\Controllers\ChainNodeController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DetectedDeviceController;
use App\Http\Controllers\FaultController;
use App\Http\Controllers\MikrotikDeviceController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ScanController;
use App\Http\Controllers\ScannerReadinessController;
use App\Http\Controllers\ScanResultController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\SiteController;
use App\Services\RolePermissionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the monitoring screens for roles that may view routers.
 */
class RequireMonitoringAccess
{
    private const CONTROLLERS = [
        AccessPointController::class,
        ActivityController::class,
        AlertController::class,
        ChainController::class,
        ChainNodeController::class,
        DashboardController::class,
        DetectedDeviceController::class,
        FaultController::class,
        MikrotikDeviceController::class,
        ReportController::class,
        ScanController::class,
        ScannerReadinessController::class,
        ScanResultController::class,
        SetupController::class,
        SiteController::class,
    ];

    public function __construct(private readonly RolePermissionService $permissions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $name = $route?->getName();
        $user = $request->user();

        if ($user === null || $route === null) {
            return $next($request);
        }

        $monitored = $name === 'notification-settings.index'
            || in_array($route->getControllerClass(), self::CONTROLLERS, true);

        if (! $monitored || $this->permissions->canReadOperationalData($user)) {
            return $next($request);
        }

        if ($name === 'dashboard' && $user->is_active !== false && $this->permissions->roleOf($user) !== null) {
            return response()->view('foundation.limited-dashboard');
        }

        abort(403);
    }
}
