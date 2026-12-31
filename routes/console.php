<?php

use App\Jobs\Network\RouterScanJob;
use App\Jobs\Network\RunMonitoringScan;
use App\Jobs\Network\RunPullMonitoringScan;
use App\Models\Account;
use App\Models\AccessPoint;
use App\Models\Chain;
use App\Models\ChainNode;
use App\Models\DetectedDevice;
use App\Models\Event;
use App\Models\FaultDetection;
use App\Models\FreeScanAttempt;
use App\Models\GatewayHealth;
use App\Models\MikrotikDevice;
use App\Models\MikrotikFingerprint;
use App\Models\Plan;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\Subscription;
use App\Models\User;
use App\Services\MonitoringService;
use App\Services\DeviceObservationService;
use App\Services\DeploymentReadinessService;
use App\Services\FaultAlertService;
use App\Services\FreeScanService;
use App\Services\MacManufacturerRegistryService;
use App\Services\MikrotikScanParserService;
use App\Services\MikrotikPullMonitoringService;
use App\Services\MikrotikPushSnapshotService;
use App\Services\NetworkFaultIntelligenceService;
use App\Services\PushMonitoringFieldTrialService;
use App\Services\PushMonitoringReadinessService;
use App\Services\ProductionSmokeTestService;
use App\Services\Network\SshHostKey;
use App\Services\ScannerReadinessService;
use App\Tenancy\OperatorCommandTenant;
use App\Tenancy\TenantContext;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command(
    'macho:import-mac-registry
        {--ma-l= : Local official IEEE MA-L CSV path}
        {--ma-m= : Local official IEEE MA-M CSV path}
        {--ma-s= : Local official IEEE MA-S CSV path}
        {--iab= : Local official IEEE legacy IAB CSV path}',
    function (MacManufacturerRegistryService $registry) {
        $files = array_filter([
            'MA-L' => $this->option('ma-l'),
            'MA-M' => $this->option('ma-m'),
            'MA-S' => $this->option('ma-s'),
            'IAB' => $this->option('iab'),
        ], fn ($path) => is_string($path) && trim($path) !== '');

        try {
            $result = $registry->import($files);
        } catch (Throwable $exception) {
            $this->error('MAC registry import failed: ' . $exception->getMessage());

            return 1;
        }

        $this->info('MAC manufacturer registry cache replaced successfully.');
        $this->line('Assignments imported: ' . $result['total']);
        $this->line('Cache: ' . $result['cache_path']);

        return 0;
    }
)->purpose('Import explicitly supplied local official IEEE MAC registry CSV files');

Artisan::command('macho:run-monitoring-scans', function (MonitoringService $monitoring, TenantContext $tenant) {
    $devices = $tenant->acrossAccounts(fn () => $monitoring->dueDevices());
    $inline = RouterScanJob::runsInline();
    $summary = ['scanned' => 0, 'skipped' => 0, 'failed' => 0];

    foreach ($devices as $device) {
        $outcome = RunMonitoringScan::forDevice($device)->enqueue();

        if (! $inline) {
            $this->line($device->name . ': queued.');
            continue;
        }

        $result = $outcome ?? ['status' => 'skipped', 'message' => 'Skipped.'];
        $this->line($device->name . ': ' . $result['message']);
        $status = $result['status'] ?? 'skipped';
        $summary[isset($summary[$status]) ? $status : 'skipped']++;
    }

    if (! $inline) {
        $this->info('Monitoring scans queued: ' . $devices->count() . '.');

        return;
    }

    $this->info(
        'Monitoring scans complete. Scanned: ' . $summary['scanned']
        . ', failed: ' . $summary['failed']
        . ', skipped: ' . $summary['skipped'] . '.'
    );
})->purpose('Queue due MACHO APP continuous monitoring scans');

Artisan::command('macho:run-pull-monitoring {--limit=10 : Maximum due gateways to process} {--device= : Only process one gateway ID} {--dry-run : Show due gateways without scanning}', function (MikrotikPullMonitoringService $pullMonitoring, TenantContext $tenant) {
    $limit = max(1, (int) $this->option('limit'));
    $deviceId = filled($this->option('device')) ? (int) $this->option('device') : null;
    $dryRun = (bool) $this->option('dry-run');

    if ($dryRun) {
        $summary = $tenant->acrossAccounts(fn () => $pullMonitoring->runDue(
            limit: $limit,
            deviceId: $deviceId,
            dryRun: true,
            line: fn (string $line) => $this->line($line)
        ));
    } else {
        $devices = $tenant->acrossAccounts(fn () => $pullMonitoring->dueDevices($limit, $deviceId));
        $inline = RouterScanJob::runsInline();
        $summary = ['succeeded' => 0, 'failed' => 0, 'skipped' => 0, 'dry_run' => 0];

        foreach ($devices as $device) {
            $outcome = RunPullMonitoringScan::forDevice($device)->enqueue();
    
            if (! $inline) {
                $this->line($device->name . ': queued.');
                continue;
            }

            $result = $outcome ?? ['status' => 'skipped', 'message' => 'Skipped.'];
            $status = $result['status'] ?? 'skipped';
            $summary[isset($summary[$status]) ? $status : 'skipped']++;
            $this->line($device->name . ': ' . $result['message']);
        }

        if (! $inline) {
            $this->info('Scheduled pull monitoring queued: ' . $devices->count() . '.');

            return 0;
        }
    }

    $this->info(
        'Scheduled pull monitoring complete. Succeeded: ' . $summary['succeeded']
        . ', failed: ' . $summary['failed']
        . ', skipped: ' . $summary['skipped']
        . ', dry-run: ' . $summary['dry_run'] . '.'
    );

    if ($dryRun) {
        $this->warn('Dry run did not contact any MikroTik gateway or save scan results.');
    }

    return 0;
})->purpose('Queue due scheduled pull monitors using the existing read-only scanner path');

Artisan::command('macho:reset-ssh-host-key {mikrotikDevice : MikroTik gateway ID}', function (SshHostKey $hostKeys, TenantContext $tenant) {
    $device = $tenant->acrossAccounts(fn () => MikrotikDevice::find((int) $this->argument('mikrotikDevice')));

    if (! $device) {
        $this->error('MikroTik gateway not found.');

        return 1;
    }

    $this->line('Previous fingerprint: ' . (SshHostKey::fingerprint($device->ssh_host_key) ?? 'none'));
    $hostKeys->reset($device);
    $this->info('Pinned SSH host key cleared. The next successful connection pins a new key.');

    return 0;
})->purpose('Clear the pinned SSH host key of a MikroTik gateway');

Artisan::command('macho:pull-monitor-device {mikrotikDevice : MikroTik gateway ID} {--dry-run : Show what would run without scanning}', function (MikrotikPullMonitoringService $pullMonitoring) {
    $device = OperatorCommandTenant::find(MikrotikDevice::class, $this->argument('mikrotikDevice'));

    if (! $device) {
        $this->error('MikroTik gateway not found.');

        return 1;
    }

    $result = $pullMonitoring->runDevice($device, (bool) $this->option('dry-run'));

    $this->line($device->name . ': ' . $result['message']);

    if (($result['scan_result_id'] ?? null) !== null) {
        $this->line('scan_result_id: ' . $result['scan_result_id']);
    }

    if (($result['run_id'] ?? null) !== null) {
        $this->line('pull_monitoring_run_id: ' . $result['run_id']);
    }

    return $result['status'] === 'failed' ? 1 : 0;
})->purpose('Run scheduled pull monitoring for one gateway using the read-only scanner path');

Artisan::command('macho:scanner-check', function (ScannerReadinessService $readiness) {
    $checks = $readiness->checks();
    $scannerMode = config('services.mikrotik.scanner_mode', 'mock');
    $failures = 0;

    $pass = fn (string $message) => $this->info('[PASS] ' . $message);
    $warn = fn (string $message) => $this->warn('[WARN] ' . $message);
    $fail = function (string $message) use (&$failures): void {
        $failures++;
        $this->error('[FAIL] ' . $message);
    };

    if (in_array($checks['scanner_mode'], ['mock', 'real'], true)) {
        $pass('Scanner mode is ' . $checks['scanner_mode'] . '.');
    } else {
        $fail('MIKROTIK_SCANNER_MODE must be mock or real.');
    }

    if (filled($checks['python_binary'])) {
        $pass('Python binary is configured.');
    } else {
        $fail('PYTHON_BINARY is not configured.');
    }

    if ($checks['python']['ok']) {
        $pass('Python executable works.');
    } elseif ($checks['scanner_mode'] === 'real') {
        $fail('Python executable did not run. Check PYTHON_BINARY.');
    } else {
        $warn('Python executable did not run. Real scanner mode will need a working Python binary.');
    }

    if ($checks['paramiko']['ok']) {
        $pass('Paramiko import works.');
    } elseif ($checks['scanner_mode'] === 'real') {
        $fail('Paramiko import failed. Run python -m pip install paramiko for the configured Python.');
    } else {
        $warn('Paramiko import failed or was skipped. Real scanner mode will need Paramiko.');
    }

    if ($checks['script_exists']) {
        $pass('scanner/mikrotik_scanner.py exists.');
    } else {
        $fail('scanner/mikrotik_scanner.py is missing.');
    }

    if ($checks['command_list_matches_allowed']) {
        $pass('Allowed command list exactly matches the approved read-only commands.');
    } else {
        $fail('Allowed command list does not match the approved read-only commands.');
    }

    if (count($checks['forbidden_findings']) === 0) {
        $pass('No forbidden MikroTik write/config commands found in scanner command list.');
    } else {
        foreach ($checks['forbidden_findings'] as $finding) {
            $fail($finding);
        }
    }

    if ($scannerMode === 'real') {
        $this->newLine();
        $this->output->writeln('Field trial next steps (read-only):');
        $this->line('  1. Confirm the dedicated MikroTik user can SSH and run only the approved print commands.');
        $this->line('  2. Run Test Connection for one gateway before starting Scan for APs.');
        $this->line('  3. Validate router identity, interface counts, and AP candidates against the physical site before confirming APs.');
        $this->output->writeln('* Build chains in physical order from the gateway-nearest AP to the downstream APs.');
        $this->warn('Do not use real-mode results as proof of topology until they are checked against the field installation.');
    }

    if ($failures > 0) {
        $this->error('MACHO APP scanner readiness check finished with ' . $failures . ' failure(s).');

        return 1;
    }

    $this->info('MACHO APP scanner readiness check passed.');

    return 0;
})->purpose('Check read-only MikroTik scanner readiness');

Artisan::command('macho:field-scan {gateway : MikroTik gateway ID} {--url=http://127.0.0.1:8080 : Base browser URL for the printed scan result link}', function (FreeScanService $freeScanService) {
    $gatewayId = (int) $this->argument('gateway');
    $baseUrl = rtrim((string) $this->option('url'), '/');

    if (config('services.mikrotik.scanner_mode', 'mock') !== 'real') {
        $this->error('ERROR_CODE=scanner_mode_not_real');
        $this->error('STAGE=preflight');
        $this->error('MESSAGE=Field scan requires MIKROTIK_SCANNER_MODE=real so it does not save mock scan data.');

        return 1;
    }

    $device = OperatorCommandTenant::find(MikrotikDevice::class, $gatewayId, ['site']);

    if (! $device) {
        $this->error('ERROR_CODE=gateway_not_found');
        $this->error('STAGE=preflight');
        $this->error('MESSAGE=No MikroTik gateway was found for ID ' . $gatewayId . '.');

        return 1;
    }

    $this->line('Running read-only field scan for gateway ID ' . $device->id . ' (' . $device->name . ').');
    $this->line('Host: ' . $device->host . ':' . $device->ssh_port);
    $this->line('Site ID: ' . $device->site_id . ' | Account ID: ' . $device->account_id);

    $request = Request::create('/artisan/macho/field-scan', 'POST', [], [], [], [
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_USER_AGENT' => 'macho:field-scan',
    ]);

    $result = OperatorCommandTenant::run($device, fn () => $freeScanService->runFieldTrial($request, $device));

    if (! ($result['success'] ?? false)) {
        $this->error('ERROR_CODE=' . ($result['error_code'] ?? 'scanner_failed'));
        $this->error('STAGE=' . ($result['stage'] ?? 'scanner'));
        $this->error('MESSAGE=' . ($result['safe_message'] ?? $result['message'] ?? 'Field scan failed.'));

        if (filled($result['technical_hint'] ?? null)) {
            $this->warn('HINT=' . $result['technical_hint']);
        }

        return 1;
    }

    $scanResult = OperatorCommandTenant::run($device, fn () => ScanResult::with(['gatewayHealth', 'detectedDevices'])->findOrFail($result['scan_result_id']));
    $devicesCount = $scanResult->detectedDevices->count();
    $apCandidatesCount = $scanResult->detectedDevices
        ->whereIn('device_category', ['likely_ap', 'possible_ap'])
        ->count();
    $health = $scanResult->gatewayHealth;
    $healthSummary = $health
        ? 'status=' . $health->status
            . ', identity=' . ($health->router_identity ?: 'unknown')
            . ', cpu=' . ($health->cpu_usage_percent ?? 'n/a') . '%'
            . ', memory_used=' . ($health->memory_used_percent ?? 'n/a') . '%'
            . ', uptime=' . ($health->uptime ?: 'unknown')
        : 'No gateway health record was saved.';

    $this->info('Field scan saved successfully.');
    $this->line('scan result ID: ' . $scanResult->id);
    $this->line('scan result URL: ' . $baseUrl . '/scan-results/' . $scanResult->id);
    $this->line('detected devices: ' . $devicesCount);
    $this->line('AP candidates: ' . $apCandidatesCount);
    $this->line('gateway health: ' . $healthSummary);

    return 0;
})->purpose('Run a local read-only field scan for one gateway and save the scan result');

Artisan::command('macho:rescore-scan {scanResult : Scan result ID}', function (MikrotikScanParserService $parser) {
    $scanResult = OperatorCommandTenant::find(ScanResult::class, $this->argument('scanResult'), ['detectedDevices']);

    if (! $scanResult) {
        $this->error('Scan result not found.');

        return 1;
    }

    $rawSummary = $scanResult->raw_summary_json ?? [];
    $rawDevices = collect($rawSummary['detected_devices'] ?? [])
        ->keyBy(fn (array $device) => strtoupper((string) ($device['mac_address'] ?? '')));
    $subscriberEvidence = collect($rawSummary['mac_evidence'] ?? [])
        ->mapWithKeys(fn (array $evidence, string $mac) => [strtoupper($mac) => $evidence]);
    $neighborEvidence = collect($rawSummary['neighbor_evidence'] ?? [])
        ->mapWithKeys(fn (array $evidence, string $mac) => [strtoupper($mac) => $evidence]);
    $manufacturerEvidence = collect($rawSummary['manufacturer_evidence'] ?? [])
        ->mapWithKeys(fn (array $evidence, string $mac) => [strtoupper($mac) => $evidence]);

    if ($rawDevices->isEmpty()) {
        $this->error('Scan result does not contain saved detected-device evidence.');

        return 1;
    }

    $before = $scanResult->detectedDevices
        ->whereIn('device_category', ['likely_ap', 'possible_ap'])
        ->count();
    $updated = 0;

    foreach ($scanResult->detectedDevices as $detectedDevice) {
        if ($detectedDevice->ignored) {
            continue;
        }

        $mac = strtoupper($detectedDevice->mac_address);
        $evidence = $rawDevices->get($mac, []);
        $classified = $parser->classifyDetectedDevice(
            array_merge($evidence, [
                'mac_address' => $detectedDevice->mac_address,
                'source_bridge' => $detectedDevice->source_bridge,
                'source_dhcp' => $detectedDevice->source_dhcp,
                'source_arp' => $detectedDevice->source_arp,
                'dhcp_ip' => $detectedDevice->dhcp_ip,
                'dhcp_hostname' => $detectedDevice->dhcp_hostname,
                'arp_ip' => $detectedDevice->arp_ip,
            ]),
            $subscriberEvidence->get($mac, []),
            $neighborEvidence->get($mac, []),
            $manufacturerEvidence->get($mac, [])
        );

        $detectedDevice->update([
            'vendor' => $classified['vendor'],
            'confidence_score' => $classified['confidence_score'],
            'device_category' => $classified['device_category'],
            'detection_reasons' => $classified['detection_reasons'],
            'detection_warnings' => $classified['detection_warnings'],
        ]);

        $updated++;
    }

    $faultEvents = OperatorCommandTenant::run($scanResult, function () use ($scanResult) {
        $scanResult->refresh()->load('detectedDevices');
        app(DeviceObservationService::class)->ingestScanResult($scanResult);

        return app(NetworkFaultIntelligenceService::class)->analyzeScanResult($scanResult);
    });

    $after = $scanResult->detectedDevices
        ->whereIn('device_category', ['likely_ap', 'possible_ap'])
        ->count();

    $this->info('Scan result rescored.');
    $this->line('scan_result_id: ' . $scanResult->id);
    $this->line('devices_updated: ' . $updated);
    $this->line('ap_candidates_before: ' . $before);
    $this->line('ap_candidates_after: ' . $after);
    $this->line('fault_events_touched: ' . $faultEvents->count());

    return 0;
})->purpose('Rescore saved detected devices from existing read-only scan evidence');

Artisan::command('macho:analyze-faults {scanResult : Scan result ID}', function (NetworkFaultIntelligenceService $faults) {
    $scanResult = OperatorCommandTenant::find(ScanResult::class, $this->argument('scanResult'), ['detectedDevices', 'gatewayHealth']);

    if (! $scanResult) {
        $this->error('Scan result not found.');

        return 1;
    }

    $events = OperatorCommandTenant::run($scanResult, fn () => $faults->analyzeScanResult($scanResult));

    $this->info('Fault location intelligence analysis complete.');
    $this->line('scan_result_id: ' . $scanResult->id);
    $this->line('fault_events_touched: ' . $events->count());

    foreach ($events as $event) {
        $this->line('event #' . $event->id . ': ' . $event->severity . ' / ' . $event->suspected_scope . ' / ' . $event->title);
    }

    $this->warn('Stored-data analysis only; no MikroTik gateway was contacted.');

    return 0;
})->purpose('Analyze stored scan-result evidence for fault location intelligence without contacting a MikroTik');

Artisan::command('macho:analyze-site-faults {site : Site ID} {--device= : Optional MikroTik gateway ID}', function (NetworkFaultIntelligenceService $faults) {
    $site = OperatorCommandTenant::find(Site::class, $this->argument('site'));

    if (! $site) {
        $this->error('Site not found.');

        return 1;
    }

    $deviceId = filled($this->option('device')) ? (int) $this->option('device') : null;

    if ($deviceId !== null && ! OperatorCommandTenant::run($site, fn () => MikrotikDevice::where('site_id', $site->id)->whereKey($deviceId)->exists())) {
        $this->error('MikroTik gateway was not found for this site.');

        return 1;
    }

    $events = OperatorCommandTenant::run($site, fn () => $faults->analyzeSite($site->id, $deviceId));

    $this->info('Site fault location intelligence analysis complete.');
    $this->line('site_id: ' . $site->id);
    $this->line('device_id: ' . ($deviceId ?: 'latest'));
    $this->line('fault_events_touched: ' . $events->count());

    foreach ($events as $event) {
        $this->line('event #' . $event->id . ': ' . $event->severity . ' / ' . $event->suspected_scope . ' / ' . $event->title);
    }

    $this->warn('Stored-data analysis only; no MikroTik gateway was contacted.');

    return 0;
})->purpose('Analyze latest stored site/gateway evidence for fault location intelligence without contacting a MikroTik');

Artisan::command('macho:evaluate-fault-alerts {networkFaultEvent : Network fault event ID}', function (FaultAlertService $faultAlerts) {
    $event = OperatorCommandTenant::find(\App\Models\NetworkFaultEvent::class, $this->argument('networkFaultEvent'));

    if (! $event) {
        $this->error('Network fault event not found.');

        return 1;
    }

    $deliveries = OperatorCommandTenant::run($event, fn () => $faultAlerts->evaluate($event));

    $this->info('Fault alert evaluation complete.');
    $this->line('network_fault_event_id: ' . $event->id);
    $this->line('deliveries_touched: ' . $deliveries->count());

    foreach ($deliveries as $delivery) {
        $this->line('delivery #' . $delivery->id . ': ' . $delivery->status . ' / ' . $delivery->channel . ' / ' . $delivery->title);
    }

    $this->warn('Stored-data alert evaluation only; no MikroTik gateway was contacted.');

    return 0;
})->purpose('Evaluate notification rules for one stored network fault event without contacting a MikroTik');

Artisan::command('macho:process-fault-alerts', function (FaultAlertService $faultAlerts) {
    $summary = $faultAlerts->processPending(fn (string $line) => $this->line($line));

    $this->info('Fault alert processing complete.');
    $this->line('pending_placeholders: ' . $summary['pending_placeholders']);
    $this->line('processed_external_deliveries: ' . $summary['processed']);
    $this->warn('External placeholder channels are not sent by this command.');

    return 0;
})->purpose('Review pending fault alert placeholder deliveries without sending external notifications');

Artisan::command('macho:ingest-observations {scanResult : Scan result ID}', function (DeviceObservationService $observations) {
    $scanResult = OperatorCommandTenant::find(ScanResult::class, $this->argument('scanResult'), ['detectedDevices']);

    if (! $scanResult) {
        $this->error('Scan result not found.');

        return 1;
    }

    $ingested = OperatorCommandTenant::run($scanResult, fn () => $observations->ingestScanResult($scanResult));

    $this->info('Device observations ingested.');
    $this->line('scan_result_id: ' . $scanResult->id);
    $this->line('observations_touched: ' . $ingested->count());
    $this->line('gateway_observation_count: ' . OperatorCommandTenant::run($scanResult, fn () => $scanResult->mikrotikDevice?->deviceObservations()->count()));

    return 0;
})->purpose('Ingest device observations from an existing scan result without running a MikroTik scan');

Artisan::command('macho:simulate-routeros-push {mikrotikDevice : MikroTik gateway ID}', function (MikrotikPushSnapshotService $snapshots) {
    $device = OperatorCommandTenant::find(MikrotikDevice::class, $this->argument('mikrotikDevice'));

    if (! $device) {
        $this->error('MikroTik gateway not found.');

        return 1;
    }

    $snapshot = OperatorCommandTenant::run($device, fn () => $snapshots->ingest($device, [
        'identity' => $device->router_identity ?: $device->name,
        'routeros_version' => $device->routeros_version ?: 'test',
        'model' => $device->board_name ?: 'local-fake',
        'uptime' => '1h',
        'cpu_load' => 12,
        'free_memory' => 12345678,
        'total_memory' => 67108864,
        'interfaces' => [[
            'name' => 'ether3',
            'running' => true,
            'disabled' => false,
            'type' => 'ether',
        ]],
        'bridge_hosts' => [[
            'mac_address' => '58:B4:BB:F1:70:9C',
            'interface' => 'ether3',
            'bridge' => 'hotspot-bridge',
        ]],
        'arp_entries' => [[
            'mac_address' => '58:B4:BB:F1:70:9C',
            'ip_address' => '10.10.255.254',
            'interface' => 'hotspot-bridge',
        ]],
        'dhcp_leases' => [[
            'mac_address' => '58:B4:BB:F1:70:9C',
            'ip_address' => '10.10.255.254',
            'hostname' => 'EW1200-F1709C',
            'status' => 'bound',
        ]],
        'captured_at' => now()->toISOString(),
    ], '127.0.0.1'));

    $this->info('Local fake RouterOS push snapshot ingested.');
    $this->line('snapshot_id: ' . $snapshot->id);
    $this->line('observations_touched: ' . $snapshot->observations_touched);
    $this->warn('Simulator only; no MikroTik gateway was contacted and no token was required.');

    return 0;
})->purpose('Simulate a full RouterOS push snapshot locally without contacting a MikroTik');

Artisan::command('macho:push-snapshot-test {mikrotikDevice : MikroTik gateway ID}', function () {
    return $this->call('macho:simulate-routeros-push', [
        'mikrotikDevice' => $this->argument('mikrotikDevice'),
    ]);
})->purpose('Alias for macho:simulate-routeros-push');

Artisan::command('macho:push-readiness {mikrotikDevice : MikroTik gateway ID} {--json : Output structured readiness JSON}', function (PushMonitoringReadinessService $readiness) {
    $device = OperatorCommandTenant::find(MikrotikDevice::class, $this->argument('mikrotikDevice'));

    if (! $device) {
        $this->error('MikroTik gateway not found.');

        return 1;
    }

    $result = OperatorCommandTenant::run($device, fn () => $readiness->evaluate($device));

    if ($this->option('json')) {
        $this->line(json_encode($result, JSON_PRETTY_PRINT));

        return 0;
    }

    $this->info('Push monitoring readiness: ' . $result['label']);
    $this->line('status: ' . $result['status']);
    $this->line('endpoint_url: ' . $result['endpoint_url']);
    $this->line('recent_snapshot_count: ' . $result['recent_snapshot_count']);
    $this->line('snapshot_mode: ' . $result['snapshot_quality']['mode']);
    $this->newLine();
    $this->line('Checks:');

    foreach ($result['checks'] as $check) {
        $this->line(' - [' . strtoupper($check['status']) . '] ' . $check['title'] . ': ' . $check['message']);
    }

    $this->newLine();
    $this->line('Recommendations:');

    foreach ($result['recommendations'] as $recommendation) {
        $this->line(' - ' . $recommendation);
    }

    $this->warn('Local readiness analysis only; no MikroTik gateway was contacted, no scan was run, and no token is required.');

    return 0;
})->purpose('Analyze local field readiness for RouterOS push monitoring without contacting a MikroTik');

Artisan::command('macho:field-trial-readiness {mikrotikDevice : MikroTik gateway ID} {--json : Output structured field-trial readiness JSON}', function (PushMonitoringFieldTrialService $fieldTrials) {
    $device = OperatorCommandTenant::find(MikrotikDevice::class, $this->argument('mikrotikDevice'));

    if (! $device) {
        $this->error('MikroTik gateway not found.');

        return 1;
    }

    [$trial, $summary] = OperatorCommandTenant::run($device, function () use ($fieldTrials, $device) {
        $trial = $fieldTrials->latestOrCreate($device);
        $summary = $fieldTrials->summary($device);

        return [$summary['trial'] ?? $trial->fresh(), $summary];
    });
    $snapshot = $summary['latest_snapshot'];
    $readiness = $summary['readiness'];
    $quality = $summary['latest_snapshot_quality'];

    $payload = [
        'trial_id' => $trial?->id,
        'gateway_id' => $device->id,
        'gateway_name' => $device->name,
        'status' => $trial?->status,
        'public_app_url' => $trial?->public_app_url,
        'endpoint_url' => $trial?->endpoint_url,
        'planned_interval_minutes' => $trial?->planned_interval_minutes,
        'script_mode' => $trial?->script_mode,
        'readiness_status' => $readiness['status'],
        'readiness_label' => $readiness['label'],
        'heartbeat_verified' => $summary['heartbeat_verified'],
        'full_snapshot_verified' => $summary['full_snapshot_verified'],
        'latest_snapshot_id' => $snapshot?->id,
        'latest_snapshot_received_at' => $snapshot?->received_at?->toIso8601String(),
        'snapshot_quality' => $quality,
        'last_error' => $trial?->last_error,
        'checklist' => $summary['checklist'],
        'local_only' => true,
    ];

    if ($this->option('json')) {
        $this->line(json_encode($payload, JSON_PRETTY_PRINT));

        return 0;
    }

    $this->info('Push monitoring field trial readiness: ' . $readiness['label']);
    $this->line('trial_id: ' . ($trial?->id ?? 'none'));
    $this->line('status: ' . ($trial?->status ?? 'not_started'));
    $this->line('gateway_id: ' . $device->id);
    $this->line('endpoint_url: ' . ($trial?->endpoint_url ?? $readiness['endpoint_url']));
    $this->line('planned_interval_minutes: ' . ($trial?->planned_interval_minutes ?? PushMonitoringFieldTrialService::DEFAULT_INTERVAL_MINUTES));
    $this->line('script_mode: ' . ($trial?->script_mode ?? 'heartbeat'));
    $this->line('latest_snapshot_id: ' . ($snapshot?->id ?? 'none'));
    $this->line('snapshot_mode: ' . $quality['mode']);
    $this->line('heartbeat_verified: ' . ($summary['heartbeat_verified'] ? 'yes' : 'no'));
    $this->line('full_snapshot_verified: ' . ($summary['full_snapshot_verified'] ? 'yes' : 'no'));

    if ($trial?->last_error) {
        $this->warn('last_error: ' . $trial->last_error);
    }

    $this->newLine();
    $this->line('Checklist:');

    foreach ($summary['checklist'] as $item) {
        $this->line(' - [' . (($item['complete'] ?? false) ? 'DONE' : 'OPEN') . '] ' . $item['label']);
    }

    $this->newLine();
    $this->line('Next action: ' . $readiness['next_action']);
    $this->warn('Local field-trial analysis only; no MikroTik gateway was contacted, no scan was run, and no token is required.');

    return 0;
})->purpose('Analyze local push monitoring field-trial readiness without contacting a MikroTik');

Artisan::command('macho:deployment-readiness {--json : Output structured readiness JSON}', function (DeploymentReadinessService $readiness) {
    $result = $readiness->evaluate();

    if ($this->option('json')) {
        $this->line(json_encode($result, JSON_PRETTY_PRINT));

        return $result['status'] === 'not_ready' ? 1 : 0;
    }

    $badge = match ($result['status']) {
        'ready' => 'READY',
        'warning' => 'WARNING',
        default => 'NOT READY',
    };

    $this->info('Public HTTPS deployment readiness: ' . $badge);
    $this->line('status: ' . $result['status']);
    $this->line('app_url: ' . ($result['app_url'] ?: 'unset'));
    $this->line('host: ' . ($result['url']['host'] ?: 'unknown'));
    $this->line('scheme: ' . ($result['url']['scheme'] ?: 'unknown'));
    $this->newLine();
    $this->line('Checks:');

    foreach ($result['checks'] as $check) {
        $this->line(' - [' . strtoupper($check['status']) . '] ' . $check['title'] . ': ' . $check['message']);
    }

    $this->newLine();
    $this->line('Next recommended action: ' . $result['next_action']);

    if ($result['recommendations'] !== []) {
        $this->newLine();
        $this->line('Recommendations:');

        foreach ($result['recommendations'] as $recommendation) {
            $this->line(' - ' . $recommendation);
        }
    }

    $this->warn('Local deployment readiness analysis only; no MikroTik gateway was contacted, no scan was run, no notification was sent, and no .env value was changed.');

    return $result['status'] === 'not_ready' ? 1 : 0;
})->purpose('Analyze public HTTPS deployment readiness for field push monitoring without external calls');

Artisan::command('macho:production-smoke-test {--json : Output structured smoke-test JSON}', function (ProductionSmokeTestService $smokeTest) {
    $result = $smokeTest->evaluate();

    if ($this->option('json')) {
        $this->line(json_encode($result, JSON_PRETTY_PRINT));

        return $result['status'] === 'not_ready' ? 1 : 0;
    }

    $badge = match ($result['status']) {
        'ready' => 'READY',
        'warning' => 'WARNING',
        default => 'NOT READY',
    };

    $this->info('Production smoke test: ' . $badge);
    $this->line('status: ' . $result['status']);
    $this->line('deployment_readiness_status: ' . $result['deployment_readiness_status']);
    $this->newLine();
    $this->line('Checks:');

    foreach ($result['checks'] as $check) {
        $this->line(' - [' . strtoupper($check['status']) . '] ' . $check['title'] . ': ' . $check['message']);
    }

    $this->newLine();
    $this->line('Deployment next action: ' . $result['deployment_next_action']);

    if ($result['recommendations'] !== []) {
        $this->newLine();
        $this->line('Recommendations:');

        foreach ($result['recommendations'] as $recommendation) {
            $this->line(' - ' . $recommendation);
        }
    }

    $this->warn('Local production smoke test only; no MikroTik gateway was contacted, no scan was run, no notification was sent, and no .env value was changed.');

    return $result['status'] === 'not_ready' ? 1 : 0;
})->purpose('Run local-only production smoke checks without contacting MikroTik or external services');

Artisan::command('macho:seed-demo', function () {
    $this->call('db:seed', [
        '--class' => DemoDataSeeder::class,
        '--force' => true,
    ]);

    $this->newLine();
    $this->info('MACHO APP demo data is ready.');
    $this->line('Login: ' . DemoDataSeeder::DEMO_EMAIL);
    $this->line('Password: password');
    $this->newLine();
    $this->line('Open these demo pages:');
    foreach (['/dashboard', '/sites', '/access-points', '/chains', '/faults', '/alerts', '/reports'] as $path) {
        $this->line(' - ' . url($path));
    }

    return 0;
})->purpose('Seed the safe MACHO APP demo account and showcase data');

Artisan::command('macho:reset-demo {--force : Allow reset in production}', function () {
    if (app()->environment('production') && ! $this->option('force')) {
        $this->error('Refusing to reset demo data in production without --force.');

        return 1;
    }

    $demoUser = User::where('email', DemoDataSeeder::DEMO_EMAIL)->first();
    $account = $demoUser?->account ?: Account::where('email', DemoDataSeeder::DEMO_EMAIL)
        ->orWhere('company_name', DemoDataSeeder::DEMO_COMPANY)
        ->first();

    if (! $account) {
        $this->info('No demo account found. Deleted 0 records.');

        return 0;
    }

    $accountId = $account->id;
    $deleted = OperatorCommandTenant::run((int) $accountId, function () use ($accountId) {
        $siteIds = Site::where('account_id', $accountId)->pluck('id');
        $scanIds = ScanResult::where('account_id', $accountId)->pluck('id');
        $chainIds = Chain::where('account_id', $accountId)->pluck('id');
        $gatewayIds = MikrotikDevice::where('account_id', $accountId)->pluck('id');
        $fingerprintIds = MikrotikFingerprint::whereIn('first_mikrotik_device_id', $gatewayIds)->pluck('id');

        $deleted = [
            'events' => Event::where('account_id', $accountId)->delete(),
            'fault_detections' => FaultDetection::where('account_id', $accountId)->delete(),
            'chain_nodes' => ChainNode::where('account_id', $accountId)->orWhereIn('chain_id', $chainIds)->delete(),
            'chains' => Chain::where('account_id', $accountId)->delete(),
            'detected_devices' => DetectedDevice::where('account_id', $accountId)->orWhereIn('scan_result_id', $scanIds)->delete(),
            'gateway_health' => GatewayHealth::where('account_id', $accountId)->orWhereIn('scan_result_id', $scanIds)->delete(),
            'free_scan_attempts' => FreeScanAttempt::where('account_id', $accountId)->delete(),
            'mikrotik_pull_monitoring_runs' => class_exists(\App\Models\MikrotikPullMonitoringRun::class)
                ? \App\Models\MikrotikPullMonitoringRun::where('account_id', $accountId)->delete()
                : 0,
            'scan_results' => ScanResult::where('account_id', $accountId)->delete(),
            'access_points' => AccessPoint::where('account_id', $accountId)->delete(),
            'mikrotik_fingerprints' => MikrotikFingerprint::whereIn('id', $fingerprintIds)->delete(),
            'mikrotik_devices' => MikrotikDevice::where('account_id', $accountId)->delete(),
            'sites' => Site::whereIn('id', $siteIds)->delete(),
            'subscriptions' => Subscription::where('account_id', $accountId)->delete(),
            'users' => User::where('account_id', $accountId)
                ->where('email', DemoDataSeeder::DEMO_EMAIL)
                ->delete(),
        ];

        return $deleted;
    });

    $deleted['accounts'] = Account::whereKey($accountId)->delete();

    foreach ($deleted as $table => $count) {
        $this->line($table . ': deleted ' . $count);
    }

    return 0;
})->purpose('Reset only the MACHO APP demo account data');

Artisan::command('macho:check', function () {
    $failures = 0;

    $pass = function (string $message): void {
        $this->info('[PASS] ' . $message);
    };

    $warn = function (string $message): void {
        $this->warn('[WARN] ' . $message);
    };

    $fail = function (string $message) use (&$failures): void {
        $failures++;
        $this->error('[FAIL] ' . $message);
    };

    if (filled(config('app.key')) && ! str_contains((string) config('app.key'), 'GENERATE_WITH_ARTISAN_KEY_GENERATE')) {
        $pass('APP_KEY is configured.');
    } else {
        $fail('APP_KEY is missing or still a placeholder. Run php artisan key:generate.');
    }

    try {
        DB::connection()->getPdo();
        $pass('Database connection works.');
    } catch (Throwable $exception) {
        $fail('Database connection failed. Check DB_* environment values.');
    }

    foreach (['accounts', 'plans', 'sites', 'mikrotik_devices', 'scan_results', 'access_points', 'chains', 'fault_detections'] as $table) {
        if (Schema::hasTable($table)) {
            $pass('Required table exists: ' . $table . '.');
        } else {
            $fail('Required table is missing: ' . $table . '. Run php artisan migrate --force.');
        }
    }

    foreach (['home' => 'public landing page', 'setup.index' => 'guided setup', 'health' => 'health endpoint'] as $routeName => $label) {
        if (Route::has($routeName)) {
            $pass('Route exists for ' . $label . '.');
        } else {
            $fail('Required route is missing for ' . $label . '.');
        }
    }

    if (app()->environment('production') && config('app.debug')) {
        $fail('APP_DEBUG must be false in production.');
    } elseif (! app()->environment('production')) {
        $warn('Application is not running in production; verify APP_ENV and APP_DEBUG before deployment.');
    }

    $scannerMode = config('services.mikrotik.scanner_mode', 'mock');
    if (in_array($scannerMode, ['mock', 'real'], true)) {
        $pass('MikroTik scanner mode is ' . $scannerMode . '.');
    } else {
        $fail('MIKROTIK_SCANNER_MODE must be mock or real.');
    }

    if ($scannerMode === 'real') {
        if (filled(config('services.mikrotik.python_binary'))) {
            $pass('Python binary is configured for real scanner mode.');
        } else {
            $fail('PYTHON_BINARY is required when MIKROTIK_SCANNER_MODE=real.');
        }

        if (is_file(base_path('scanner/mikrotik_scanner.py'))) {
            $pass('Read-only MikroTik scanner script exists.');
        } else {
            $fail('scanner/mikrotik_scanner.py is missing.');
        }
    } else {
        $warn('Real scanner checks skipped because scanner mode is mock.');
    }

    try {
        if (Plan::active()->exists()) {
            $pass('Active plans exist.');
        } else {
            $fail('No active plans found. Run php artisan db:seed --class=PlanSeeder.');
        }
    } catch (Throwable $exception) {
        $fail('Could not check plans. Run migrations first.');
    }

    foreach ([storage_path('app'), storage_path('framework'), storage_path('logs'), base_path('bootstrap/cache')] as $path) {
        if (is_dir($path) && is_writable($path)) {
            $pass($path . ' is writable.');
        } elseif (is_dir($path)) {
            $fail($path . ' exists but is not writable.');
        } else {
            $fail($path . ' is missing.');
        }
    }

    if ($failures > 0) {
        $this->error('MACHO APP readiness check finished with ' . $failures . ' failure(s).');

        return 1;
    }

    $this->info('MACHO APP readiness check passed.');

    return 0;
})->purpose('Check MACHO APP deployment readiness');

Schedule::command('macho:run-monitoring-scans')->everyMinute()->withoutOverlapping(10)->onOneServer();
Schedule::command('macho:run-pull-monitoring --limit=10')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
