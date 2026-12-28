<?php

namespace App\Http\Controllers;

use App\Contracts\AuditLogger;
use App\Models\Event;
use App\Models\MikrotikDevice;
use App\Models\Site;
use App\Services\FreeScanService;
use App\Services\AlertService;
use App\Services\MikrotikScannerService;
use App\Services\MikrotikPullMonitoringService;
use App\Services\MonitoringService;
use App\Services\NetworkAssetRemoval;
use App\Services\PlanLimitService;
use App\Services\RolePermissionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MikrotikDeviceController extends Controller
{
    public function create(Request $request, Site $site, RolePermissionService $permissions): View
    {
        $permissions->ensureCanManageOperationalData($request->user());
        $this->authorizeSite($request, $site);

        return view('mikrotik-devices.create', [
            'site' => $site,
        ]);
    }

    public function store(Request $request, Site $site, PlanLimitService $planLimits, AlertService $alerts, RolePermissionService $permissions): RedirectResponse
    {
        $permissions->ensureCanManageOperationalData($request->user());
        $this->authorizeSite($request, $site);
        $account = $request->user()->account;

        $request->validate($this->gatewayRules());

        if (! $planLimits->canCreateMikrotik($account)) {
            $alerts->createAlert(
                $account->id,
                $site->id,
                'plan_limit_blocked',
                'warning',
                'MikroTik plan limit reached',
                'A MikroTik gateway could not be added because this account reached its plan limit.'
            );

            return back()
                ->withInput()
                ->with('error', 'You have reached your plan MikroTik limit. Upgrade from Billing to add more gateways.');
        }

        MikrotikDevice::create([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'name' => $request->name,
            'host' => $request->host,
            'ssh_port' => $request->ssh_port,
            'username' => $request->username,
            'encrypted_password' => $request->filled('password')
                ? $request->password
                : null,
            'connection_type' => $request->connection_type,
            'status' => 'pending',
        ]);

        return redirect()
            ->route('sites.show', $site)
            ->with('success', 'MikroTik device added successfully.');
    }

    public function edit(Request $request, Site $site, MikrotikDevice $mikrotikDevice, RolePermissionService $permissions): View
    {
        $permissions->ensureCanManageOperationalData($request->user());
        $this->authorizeSite($request, $site);
        $this->authorizeDevice($site, $mikrotikDevice);

        return view('mikrotik-devices.edit', [
            'site' => $site,
            'device' => $mikrotikDevice,
        ]);
    }

    public function update(Request $request, Site $site, MikrotikDevice $mikrotikDevice, RolePermissionService $permissions, AuditLogger $audit): RedirectResponse
    {
        $permissions->ensureCanManageOperationalData($request->user());
        $this->authorizeSite($request, $site);
        $this->authorizeDevice($site, $mikrotikDevice);

        $validated = $request->validate($this->gatewayRules());
        $password = $validated['password'] ?? null;
        unset($validated['password']);

        $endpointChanged = $validated['host'] !== $mikrotikDevice->host
            || (int) $validated['ssh_port'] !== (int) $mikrotikDevice->ssh_port;
        $hasStoredPassword = filled($mikrotikDevice->getRawOriginal('encrypted_password'));

        if ($endpointChanged && $hasStoredPassword && blank($password)) {
            throw ValidationException::withMessages([
                'password' => 'Enter the password again when changing the gateway host or port.',
            ]);
        }

        $fields = array_keys($validated);
        $old = $mikrotikDevice->only($fields);
        $mikrotikDevice->fill($validated);

        if (filled($password)) {
            $mikrotikDevice->encrypted_password = $password;
        }

        if ($endpointChanged) {
            $mikrotikDevice->ssh_host_key = null;
            $mikrotikDevice->status = 'pending';
        }

        $mikrotikDevice->save();
        $audit->record('gateway.updated', $mikrotikDevice, $old, $mikrotikDevice->only($fields), [
            'login_replaced' => filled($password),
        ]);

        return redirect()
            ->route('sites.show', $site)
            ->with('success', 'MikroTik device updated successfully.');
    }

    public function destroy(Request $request, Site $site, MikrotikDevice $mikrotikDevice, RolePermissionService $permissions, NetworkAssetRemoval $removal): RedirectResponse
    {
        $permissions->ensureCanManageOperationalData($request->user());
        $this->authorizeSite($request, $site);
        $this->authorizeDevice($site, $mikrotikDevice);

        if ($reason = $removal->deleteGateway($mikrotikDevice)) {
            return redirect()->route('mikrotik-devices.edit', [$site, $mikrotikDevice])->with('error', $reason);
        }

        return redirect()
            ->route('sites.show', $site)
            ->with('success', 'MikroTik device deleted successfully.');
    }

    public function test(Request $request, Site $site, MikrotikDevice $mikrotikDevice, MikrotikScannerService $scanner, AlertService $alerts, RolePermissionService $permissions): RedirectResponse
    {
        $permissions->ensureCanRunOperationalActions($request->user());
        $this->authorizeSite($request, $site);
        $this->authorizeDevice($site, $mikrotikDevice);

        if (config('services.mikrotik.scanner_mode', 'mock') === 'mock') {
            $mikrotikDevice->update([
                'status' => 'online',
                'last_seen_at' => now(),
            ]);

            Event::log(
                $request->user()->account_id,
                $site->id,
                'mikrotik_test_success',
                'info',
                'MikroTik test successful',
                $mikrotikDevice->name . ' responded in mock mode.',
                $mikrotikDevice->id,
                'MikrotikDevice',
                $mikrotikDevice->id
            );

            return redirect()
                ->route('sites.show', $site)
                ->with('success', 'Mock connection successful. This simulates a reachable MikroTik.');
        }

        $result = $scanner->testConnection($mikrotikDevice);

        if ($result['success'] ?? false) {
            $mikrotikDevice->update([
                'status' => 'online',
                'last_seen_at' => now(),
            ]);

            Event::log(
                $request->user()->account_id,
                $site->id,
                'mikrotik_test_success',
                'info',
                'MikroTik test successful',
                $mikrotikDevice->name . ' responded to read-only connection test.',
                $mikrotikDevice->id,
                'MikrotikDevice',
                $mikrotikDevice->id
            );

            return redirect()
                ->route('sites.show', $site)
                ->with('success', 'MikroTik connection successful. Router responded to read-only scan.');
        }

        if ($this->shouldMarkGatewayOffline($result)) {
            $mikrotikDevice->update([
                'status' => 'offline',
            ]);
        }

        $failureMessage = $this->connectionFailureMessage($mikrotikDevice, $result);

        $event = Event::log(
            $request->user()->account_id,
            $site->id,
            'mikrotik_test_failed',
            'warning',
            'MikroTik test failed',
            $failureMessage,
            $mikrotikDevice->id,
            'MikrotikDevice',
            $mikrotikDevice->id
        );

        $alerts->createFromEvent($event);

        return redirect()
            ->route('sites.show', $site)
            ->with('error', $failureMessage);
    }

    public function freeScan(Request $request, Site $site, MikrotikDevice $mikrotikDevice, FreeScanService $freeScanService, AlertService $alerts, RolePermissionService $permissions): RedirectResponse
    {
        $permissions->ensureCanRunOperationalActions($request->user());
        $this->authorizeSite($request, $site);
        $this->authorizeDevice($site, $mikrotikDevice);

        $result = $freeScanService->runFieldTrial($request, $mikrotikDevice);

        if ($result['success'] ?? false) {
            return redirect()
                ->route('scan-results.show', $result['scan_result_id'])
                ->with('success', $result['message']);
        }

        if (! ($result['alert_created'] ?? false)) {
            $failureMessage = $this->scanFailureMessage($mikrotikDevice, $result);

            $alerts->createAlert(
                $request->user()->account_id,
                $site->id,
                'ap_scan_failed',
                'warning',
                'AP scan failed',
                $failureMessage,
                $mikrotikDevice->id,
                'MikrotikDevice',
                $mikrotikDevice->id
            );
        } else {
            $failureMessage = $this->scanFailureMessage($mikrotikDevice, $result);
        }

        return redirect()
            ->route('sites.show', $site)
            ->with('error', $failureMessage);
    }

    public function updateMonitoring(
        Request $request,
        Site $site,
        MikrotikDevice $mikrotikDevice,
        PlanLimitService $planLimits,
        MonitoringService $monitoring,
        RolePermissionService $permissions
    ): RedirectResponse {
        $permissions->ensureCanManageOperationalData($request->user());

        $this->authorizeSite($request, $site);
        $this->authorizeDevice($site, $mikrotikDevice);

        $validated = $request->validate([
            'monitoring_action' => ['required', 'string', 'in:enable,disable,update_interval'],
            'scan_interval_minutes' => ['nullable', 'integer', 'in:' . implode(',', MonitoringService::ALLOWED_INTERVALS)],
        ]);

        if ($validated['monitoring_action'] === 'disable') {
            $mikrotikDevice->update([
                'monitoring_enabled' => false,
                'next_scheduled_scan_at' => null,
            ]);

            return back()->with('success', 'Continuous monitoring disabled for this MikroTik.');
        }

        if (! $planLimits->canUseContinuousMonitoring($request->user()->account)) {
            return back()->with('error', 'Your current plan does not include continuous monitoring. Open Billing to upgrade.');
        }

        $interval = (int) ($validated['scan_interval_minutes'] ?? $mikrotikDevice->scan_interval_minutes ?: 60);

        $mikrotikDevice->fill([
            'scan_interval_minutes' => $interval,
        ]);

        if ($validated['monitoring_action'] === 'enable') {
            $mikrotikDevice->monitoring_enabled = true;
            $mikrotikDevice->next_scheduled_scan_at = now();
        } else {
            $mikrotikDevice->next_scheduled_scan_at = $monitoring->nextRunAt($mikrotikDevice);
        }

        $mikrotikDevice->save();

        return back()->with('success', 'Continuous monitoring settings updated.');
    }

    public function updatePushMonitoring(Request $request, Site $site, MikrotikDevice $mikrotikDevice, RolePermissionService $permissions): RedirectResponse
    {
        $permissions->ensureCanManageOperationalData($request->user());
        $this->authorizeSite($request, $site);
        $this->authorizeDevice($site, $mikrotikDevice);

        $validated = $request->validate([
            'push_action' => ['required', 'string', 'in:enable,rotate,disable'],
        ]);

        if ($validated['push_action'] === 'disable') {
            $mikrotikDevice->update([
                'push_enabled' => false,
                'push_token_hash' => null,
            ]);

            return back()->with('success', 'Push snapshot monitoring disabled and token revoked.');
        }

        if (! app(PlanLimitService::class)->canUseContinuousMonitoring($request->user()->account)) {
            return back()->with('error', 'Your current plan does not include push monitoring. Open Billing to upgrade.');
        }

        $token = 'macho_' . Str::random(64);

        $mikrotikDevice->update([
            'push_enabled' => true,
            'push_token_hash' => Hash::make($token),
            'push_token_last_rotated_at' => now(),
        ]);

        return back()
            ->with('success', $validated['push_action'] === 'rotate'
                ? 'Push token rotated. Copy the new token now; it will not be shown again.'
                : 'Push snapshot monitoring enabled. Copy the token now; it will not be shown again.')
            ->with('push_token_device_id', $mikrotikDevice->id)
            ->with('push_token_once', $token);
    }

    public function updatePullMonitoring(
        Request $request,
        Site $site,
        MikrotikDevice $mikrotikDevice,
        MikrotikPullMonitoringService $pullMonitoring,
        RolePermissionService $permissions
    ): RedirectResponse {
        $permissions->ensureCanManageOperationalData($request->user());
        $this->authorizeSite($request, $site);
        $this->authorizeDevice($site, $mikrotikDevice);

        $validated = $request->validate([
            'pull_action' => ['required', 'string', 'in:enable,disable,update_interval'],
            'pull_monitoring_interval_minutes' => ['nullable', 'integer', 'in:' . implode(',', MikrotikPullMonitoringService::ALLOWED_INTERVALS)],
        ]);

        if ($validated['pull_action'] === 'disable') {
            $mikrotikDevice->update([
                'pull_monitoring_enabled' => false,
                'pull_monitoring_next_run_at' => null,
                'pull_monitoring_last_status' => 'disabled',
            ]);

            return back()->with('success', 'Scheduled pull monitoring disabled for this MikroTik.');
        }

        if (! app(PlanLimitService::class)->canUseContinuousMonitoring($request->user()->account)) {
            return back()->with('error', 'Your current plan does not include pull monitoring. Open Billing to upgrade.');
        }

        $interval = (int) ($validated['pull_monitoring_interval_minutes']
            ?? $mikrotikDevice->pull_monitoring_interval_minutes
            ?: 60);

        $mikrotikDevice->fill([
            'pull_monitoring_interval_minutes' => $interval,
        ]);

        if ($validated['pull_action'] === 'enable') {
            $mikrotikDevice->pull_monitoring_enabled = true;
            $mikrotikDevice->pull_monitoring_next_run_at = now();
            $mikrotikDevice->pull_monitoring_last_status = 'enabled';
        } else {
            $mikrotikDevice->pull_monitoring_next_run_at = $pullMonitoring->nextRunAt($mikrotikDevice);
        }

        $mikrotikDevice->save();

        return back()->with('success', 'Scheduled pull monitoring settings updated.');
    }

    private function gatewayRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'host' => ['required', 'string', 'max:255'],
            'ssh_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'username' => ['required', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'connection_type' => ['required', 'string', 'in:ssh,routeros_api,mini_agent,full_agent'],
        ];
    }

    private function authorizeSite(Request $request, Site $site): void
    {
        abort_unless(
            $site->account_id === $request->user()->account_id,
            403
        );
    }

    private function authorizeDevice(Site $site, MikrotikDevice $device): void
    {
        abort_unless(
            $device->site_id === $site->id && $device->account_id === $site->account_id,
            403
        );
    }

    private function scanFailureMessage(MikrotikDevice $device, array $result): string
    {
        $message = $result['safe_message'] ?? $result['message'] ?? 'Free scan failed.';
        $details = array_filter([
            $result['error_code'] ?? null,
            $result['stage'] ?? null,
            isset($result['process_exit_code']) ? 'exit=' . $result['process_exit_code'] : null,
            isset($result['stdout_length']) ? 'stdout=' . $result['stdout_length'] : null,
            isset($result['stderr_length']) ? 'stderr=' . $result['stderr_length'] : null,
            filled($result['safe_stderr_excerpt'] ?? null) ? 'stderr_excerpt=' . $result['safe_stderr_excerpt'] : null,
        ]);

        if ($details !== []) {
            return "Scan for APs failed for {$device->name} (gateway ID {$device->id}): {$message} ["
                . implode(' / ', $details)
                . ']';
        }

        return $message;
    }

    private function connectionFailureMessage(MikrotikDevice $device, array $result): string
    {
        $message = $this->isAppScannerProcessFailure($result)
            ? 'App scanner process failed.'
            : ($result['safe_message'] ?? $result['error'] ?? 'MikroTik connection failed.');

        $details = array_filter([
            $result['error_code'] ?? null,
            $result['stage'] ?? null,
            isset($result['process_exit_code']) ? 'exit=' . $result['process_exit_code'] : null,
            isset($result['stdout_length']) ? 'stdout=' . $result['stdout_length'] : null,
            isset($result['stderr_length']) ? 'stderr=' . $result['stderr_length'] : null,
            filled($result['safe_stderr_excerpt'] ?? null) ? 'stderr_excerpt=' . $result['safe_stderr_excerpt'] : null,
        ]);

        if ($details === []) {
            return "Test Connection failed for {$device->name} (gateway ID {$device->id}): {$message}";
        }

        return "Test Connection failed for {$device->name} (gateway ID {$device->id}): {$message} ["
            . implode(' / ', $details)
            . ']';
    }

    private function shouldMarkGatewayOffline(array $result): bool
    {
        return in_array($result['error_code'] ?? null, [
            'cannot_reach_host',
            'ssh_auth_failed',
            'ssh_auth_or_connection_failed',
            'ssh_connection_failed',
            'ssh_timeout',
        ], true);
    }

    private function isAppScannerProcessFailure(array $result): bool
    {
        if (in_array($result['stage'] ?? null, ['laravel_process', 'json_decode', 'import', 'arguments'], true)) {
            return true;
        }

        return in_array($result['error_code'] ?? null, [
            'scanner_failed',
            'scanner_no_output',
            'invalid_json',
            'python_binary_invalid',
            'scanner_script_missing',
            'paramiko_missing',
        ], true);
    }
}
