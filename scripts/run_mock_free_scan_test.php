<?php

require __DIR__ . '/../vendor/autoload.php';

$app = require_once __DIR__ . '/../bootstrap/app.php';

// Bootstrap the framework (providers, config, DB, etc.)
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use App\Models\Account;
use App\Models\Site;
use App\Models\MikrotikDevice;
use App\Models\ScanResult;
use App\Models\GatewayHealth;
use App\Models\DetectedDevice;
use App\Models\MikrotikFingerprint;
use App\Models\FreeScanAttempt;

echo "Seeding test data...\n";

// Create account
$account = Account::create([
    'company_name' => 'MockCo ' . Str::random(6),
    'status' => 'trial',
]);

$app->make(App\Tenancy\TenantContext::class)->set($account);

// Create site
$site = Site::create([
    'account_id' => $account->id,
    'name' => 'Mock Site ' . Str::random(4),
]);

// Create mikrotik device
$device = MikrotikDevice::create([
    'account_id' => $account->id,
    'site_id' => $site->id,
    'name' => 'Mock MikroTik',
    'host' => '192.168.88.1',
    'ssh_port' => 22,
    'username' => 'admin',
    'encrypted_password' => null,
    'connection_type' => 'ssh',
]);

// Prepare request with IP and user agent
$server = [
    'REMOTE_ADDR' => '127.0.0.1',
    'HTTP_USER_AGENT' => 'MockFreeScanTest/1.0',
];

$request = Request::create('/', 'POST', [], [], [], $server);

/** @var \App\Services\FreeScanService $freeScanService */
$freeScanService = $app->make(App\Services\FreeScanService::class);

function counts()
{
    return [
        'scan_results' => ScanResult::count(),
        'gateway_health' => GatewayHealth::count(),
        'detected_devices' => DetectedDevice::count(),
        'mikrotik_fingerprints' => MikrotikFingerprint::count(),
        'free_scan_attempts' => FreeScanAttempt::count(),
    ];
}

echo "Counts before scan: \n";
print_r(counts());

echo "\nRunning first mock free scan...\n";
$result1 = $freeScanService->run($request, $device);
print_r($result1);

echo "Counts after first scan: \n";
print_r(counts());

echo "\nRunning second mock free scan (should be blocked)...\n";
$result2 = $freeScanService->run($request, $device);
print_r($result2);

echo "Counts after second attempt: \n";
print_r(counts());

echo "\nDone.\n";
