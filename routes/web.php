<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DetectedDeviceController;
use App\Http\Controllers\AccessPointController;
use App\Http\Controllers\ChainController;
use App\Http\Controllers\ChainNodeController;
use App\Http\Controllers\FaultController;
use App\Http\Controllers\MikrotikDeviceController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ScanController;
use App\Http\Controllers\ScannerReadinessController;
use App\Http\Controllers\ScanResultController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\TeamController;
use App\Http\Middleware\EnsureActiveSubscription;
use App\Http\Middleware\EnsurePlanFeature;
use App\Http\Middleware\Foundation\RequireMonitoringAccess;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
})->name('home');

Route::view('/features', 'public.features')->name('features');
Route::view('/pricing', 'public.pricing')->name('pricing');
Route::view('/about', 'public.about')->name('about');

Route::get('/manifest.webmanifest', function () {
    return response(file_get_contents(public_path('manifest.webmanifest')), 200, [
        'Content-Type' => 'application/manifest+json; charset=utf-8',
        'Cache-Control' => 'public, max-age=3600',
    ]);
})->name('pwa.manifest');

Route::get('/macho-icon.svg', function () {
    return response(file_get_contents(public_path('macho-icon.svg')), 200, [
        'Content-Type' => 'image/svg+xml; charset=utf-8',
        'Cache-Control' => 'public, max-age=86400',
    ]);
})->name('pwa.icon');

Route::get('/health', function () {
    return response()->json([
        'ok' => true,
        'status' => 'ok',
        'app' => config('app.name'),
        'timestamp' => now()->toISOString(),
    ]);
})->name('health');

Route::middleware(['auth', 'verified', EnsureActiveSubscription::class, RequireMonitoringAccess::class])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])
        ->name('dashboard');

    Route::get('/setup', [SetupController::class, 'index'])
        ->name('setup.index');

    Route::get('/scans', [ScanController::class, 'index'])
        ->name('scans.index');

    Route::get('/activity', [ActivityController::class, 'index'])
        ->name('activity.index');

    Route::get('/alerts', [AlertController::class, 'index'])
        ->middleware(EnsurePlanFeature::class.':alerts')
        ->name('alerts.index');

    Route::view('/notification-settings', 'notification-settings.index')
        ->middleware(EnsurePlanFeature::class.':alerts')
        ->name('notification-settings.index');

    Route::post('/alerts/{alert}/read', [AlertController::class, 'markRead'])
        ->middleware(EnsurePlanFeature::class.':alerts')
        ->name('alerts.read');

    Route::post('/alerts/read-all', [AlertController::class, 'markAllRead'])
        ->middleware(EnsurePlanFeature::class.':alerts')
        ->name('alerts.read-all');

    Route::get('/billing', [BillingController::class, 'index'])
        ->name('billing.index');

    Route::get('/team', [TeamController::class, 'index'])
        ->name('team.index');

    Route::post('/team', [TeamController::class, 'store'])
        ->name('team.store');

    Route::patch('/team/{member}', [TeamController::class, 'update'])
        ->name('team.update');

    Route::delete('/team/{member}', [TeamController::class, 'destroy'])
        ->name('team.destroy');

    Route::get('/reports', [ReportController::class, 'index'])
        ->middleware(EnsurePlanFeature::class.':reports')
        ->name('reports.index');

    Route::get('/reports/access-points', [ReportController::class, 'accessPoints'])
        ->middleware(EnsurePlanFeature::class.':reports')
        ->name('reports.access-points');

    Route::get('/reports/access-points.csv', [ReportController::class, 'accessPointsCsv'])
        ->middleware(EnsurePlanFeature::class.':reports')
        ->name('reports.access-points.csv');

    Route::get('/reports/scans', [ReportController::class, 'scans'])
        ->middleware(EnsurePlanFeature::class.':reports')
        ->name('reports.scans');

    Route::get('/reports/scans.csv', [ReportController::class, 'scansCsv'])
        ->middleware(EnsurePlanFeature::class.':reports')
        ->name('reports.scans.csv');

    Route::get('/reports/faults', [ReportController::class, 'faults'])
        ->middleware(EnsurePlanFeature::class.':reports')
        ->name('reports.faults');

    Route::get('/reports/faults.csv', [ReportController::class, 'faultsCsv'])
        ->middleware(EnsurePlanFeature::class.':reports')
        ->name('reports.faults.csv');

    Route::get('/reports/site-health', [ReportController::class, 'siteHealth'])
        ->middleware(EnsurePlanFeature::class.':reports')
        ->name('reports.site-health');

    Route::get('/reports/chain-maps', [ReportController::class, 'chainMaps'])
        ->middleware(EnsurePlanFeature::class.':reports')
        ->name('reports.chain-maps');

    Route::get('/scanner-readiness', [ScannerReadinessController::class, 'index'])
        ->name('scanner-readiness.index');

    Route::get('/sites', [SiteController::class, 'index'])
        ->name('sites.index');

    Route::get('/sites/create', [SiteController::class, 'create'])
        ->name('sites.create');

    Route::post('/sites', [SiteController::class, 'store'])
        ->name('sites.store');

    Route::get('/sites/{site}', [SiteController::class, 'show'])
        ->name('sites.show');

    Route::get('/sites/{site}/edit', [SiteController::class, 'edit'])
        ->name('sites.edit');

    Route::patch('/sites/{site}', [SiteController::class, 'update'])
        ->name('sites.update');

    Route::delete('/sites/{site}', [SiteController::class, 'destroy'])
        ->name('sites.destroy');

    Route::patch('/sites/{site}/fault-notification-rule', [SiteController::class, 'updateFaultNotificationRule'])
        ->name('sites.fault-notification-rule.update');

    Route::get('/access-points', [AccessPointController::class, 'index'])
        ->name('access-points.index');

    Route::get('/access-points/{accessPoint}', [AccessPointController::class, 'show'])
        ->name('access-points.show');

    Route::patch('/access-points/{accessPoint}', [AccessPointController::class, 'update'])
        ->name('access-points.update');

    Route::get('/chains', [ChainController::class, 'index'])
        ->name('chains.index');

    Route::get('/chains/create', [ChainController::class, 'create'])
        ->name('chains.create');

    Route::post('/chains', [ChainController::class, 'store'])
        ->name('chains.store');

    Route::get('/chains/{chain}', [ChainController::class, 'show'])
        ->name('chains.show');

    Route::get('/chains/{chain}/edit', [ChainController::class, 'edit'])
        ->name('chains.edit');

    Route::patch('/chains/{chain}', [ChainController::class, 'update'])
        ->name('chains.update');

    Route::post('/chains/{chain}/nodes', [ChainNodeController::class, 'store'])
        ->name('chains.nodes.store');

    Route::delete('/chains/{chain}/nodes/{chainNode}', [ChainNodeController::class, 'destroy'])
        ->name('chains.nodes.destroy');

    Route::post('/chains/{chain}/fault-check', [ChainController::class, 'faultCheck'])
        ->middleware('throttle:macho-operational')
        ->name('chains.fault-check');

    Route::get('/faults', [FaultController::class, 'index'])
        ->name('faults.index');

    Route::get('/sites/{site}/mikrotik-devices/create', [MikrotikDeviceController::class, 'create'])
        ->name('mikrotik-devices.create');

    Route::post('/sites/{site}/mikrotik-devices', [MikrotikDeviceController::class, 'store'])
        ->name('mikrotik-devices.store');

    Route::get('/sites/{site}/mikrotik-devices/{mikrotikDevice}/edit', [MikrotikDeviceController::class, 'edit'])
        ->name('mikrotik-devices.edit');

    Route::patch('/sites/{site}/mikrotik-devices/{mikrotikDevice}', [MikrotikDeviceController::class, 'update'])
        ->name('mikrotik-devices.update');

    Route::delete('/sites/{site}/mikrotik-devices/{mikrotikDevice}', [MikrotikDeviceController::class, 'destroy'])
        ->name('mikrotik-devices.destroy');

    Route::post('/sites/{site}/mikrotik-devices/{mikrotikDevice}/test', [MikrotikDeviceController::class, 'test'])
        ->middleware('throttle:macho-operational')
        ->name('mikrotik-devices.test');

    Route::post('/sites/{site}/mikrotik-devices/{mikrotikDevice}/free-scan', [MikrotikDeviceController::class, 'freeScan'])
        ->middleware('throttle:macho-operational')
        ->name('mikrotik-devices.free-scan');

    Route::patch('/sites/{site}/mikrotik-devices/{mikrotikDevice}/monitoring', [MikrotikDeviceController::class, 'updateMonitoring'])
        ->name('mikrotik-devices.monitoring.update');

    Route::patch('/sites/{site}/mikrotik-devices/{mikrotikDevice}/push-monitoring', [MikrotikDeviceController::class, 'updatePushMonitoring'])
        ->name('mikrotik-devices.push-monitoring.update');

    Route::patch('/sites/{site}/mikrotik-devices/{mikrotikDevice}/push-field-trial', [SiteController::class, 'updatePushFieldTrial'])
        ->name('mikrotik-devices.push-field-trial.update');

    Route::patch('/sites/{site}/mikrotik-devices/{mikrotikDevice}/pull-monitoring', [MikrotikDeviceController::class, 'updatePullMonitoring'])
        ->name('mikrotik-devices.pull-monitoring.update');

    Route::get('/scan-results/{scanResult}', [ScanResultController::class, 'show'])
        ->name('scan-results.show');

    Route::post('/detected-devices/{detectedDevice}/confirm-ap', [DetectedDeviceController::class, 'confirmAsAp'])
        ->name('detected-devices.confirm-ap');

    Route::post('/detected-devices/{detectedDevice}/ignore', [DetectedDeviceController::class, 'ignore'])
        ->name('detected-devices.ignore');
});

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])
        ->name('profile.edit');

    Route::patch('/profile', [ProfileController::class, 'update'])
        ->name('profile.update');

    Route::delete('/profile', [ProfileController::class, 'destroy'])
        ->name('profile.destroy');
});

require __DIR__ . '/auth.php';

require __DIR__ . '/modules.php';
