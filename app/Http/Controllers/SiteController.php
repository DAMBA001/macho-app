<?php

namespace App\Http\Controllers;

use App\Contracts\AuditLogger;
use App\Models\Site;
use App\Models\ScanResult;
use App\Models\FaultAlertDelivery;
use App\Models\FaultNotificationRule;
use App\Models\MikrotikDevice;
use App\Models\NetworkFaultEvent;
use App\Services\DeploymentReadinessService;
use App\Services\FaultAlertService;
use App\Services\NetworkAssetRemoval;
use App\Services\OnboardingService;
use App\Services\PlanLimitService;
use App\Services\PushMonitoringFieldTrialService;
use App\Services\PushMonitoringReadinessService;
use App\Services\RolePermissionService;
use App\Services\RouterOsPushScriptGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SiteController extends Controller
{
    public function index(Request $request): View
    {
        $account = $request->user()->account;

        $sites = Site::where('account_id', $account->id)
            ->latest()
            ->latest('id')
            ->paginate(config('monitoring.per_page'));

        return view('sites.index', [
            'sites' => $sites,
        ]);
    }

    public function create(Request $request, RolePermissionService $permissions): View
    {
        $permissions->ensureCanManageOperationalData($request->user());

        return view('sites.create');
    }

    public function store(Request $request, PlanLimitService $planLimits, RolePermissionService $permissions): RedirectResponse
    {
        $permissions->ensureCanManageOperationalData($request->user());

        $account = $request->user()->account;

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ]);

        if (! $planLimits->canCreateSite($account)) {
            return back()
                ->withInput()
                ->with('error', 'You have reached your plan site limit. Upgrade from Billing to add more sites.');
        }

        Site::create([
            'account_id' => $account->id,
            'name' => $request->name,
            'location' => $request->location,
            'description' => $request->description,
            'status' => 'active',
        ]);

        return redirect()
            ->route('sites.index')
            ->with('success', 'Site created successfully.');
    }

    public function show(
        Request $request,
        Site $site,
        OnboardingService $onboarding,
        PlanLimitService $planLimits,
        RouterOsPushScriptGenerator $pushScripts,
        PushMonitoringReadinessService $pushReadiness,
        DeploymentReadinessService $deploymentReadiness
    ): View
    {
        $this->authorizeSite($request, $site);

        $site->load([
            'mikrotikDevices',
            'chains.mikrotikDevice',
            'chains.nodes.accessPoint',
            'chains.latestFaultDetection.firstMissingAp',
            'accessPoints',
        ]);
        $siteSetupProgress = $onboarding->siteSetupProgress($site);

        $recentScans = ScanResult::where('account_id', $request->user()->account_id)
            ->where('site_id', $site->id)
            ->with('mikrotikDevice')
            ->withCount([
                'detectedDevices',
                'faultDetections' => fn ($query) => $query->where('fault_type', '!=', 'healthy'),
            ])
            ->latest()
            ->limit(5)
            ->get();

        $networkFaultEvents = NetworkFaultEvent::where('account_id', $request->user()->account_id)
            ->where('site_id', $site->id)
            ->with(['mikrotikDevice', 'scanResult'])
            ->where('status', 'open')
            ->latest('last_detected_at')
            ->limit(8)
            ->get();
        $faultAlertDeliveries = FaultAlertDelivery::where('account_id', $request->user()->account_id)
            ->where('site_id', $site->id)
            ->with(['networkFaultEvent.scanResult', 'faultNotificationRule'])
            ->latest()
            ->limit(10)
            ->get();
        $faultNotificationRule = FaultNotificationRule::where('account_id', $request->user()->account_id)
            ->where('site_id', $site->id)
            ->whereNull('mikrotik_device_id')
            ->latest()
            ->first();
        $showDeploymentDetails = (bool) $request->user()->is_platform_admin;
        $routerOsPushScripts = $site->mikrotikDevices
            ->mapWithKeys(function ($device) use ($pushScripts) {
                $token = session('push_token_device_id') === $device->id ? session('push_token_once') : null;

                return [$device->id => $pushScripts->bundle($device, $token)];
            });
        $pushReadinessResults = $site->mikrotikDevices
            ->mapWithKeys(fn ($device) => [$device->id => $showDeploymentDetails
                ? $pushReadiness->evaluate($device)
                : $pushReadiness->forCustomer($pushReadiness->evaluate($device))]);
        $pushFieldTrialSummaries = $site->mikrotikDevices
            ->mapWithKeys(fn ($device) => [$device->id => app(PushMonitoringFieldTrialService::class)->summary($device)]);

        return view('sites.show', [
            'site' => $site,
            'siteSetupProgress' => $siteSetupProgress,
            'recentScans' => $recentScans,
            'networkFaultEvents' => $networkFaultEvents,
            'faultAlertDeliveries' => $faultAlertDeliveries,
            'faultNotificationRule' => $faultNotificationRule,
            'showDeploymentDetails' => $showDeploymentDetails,
            'deploymentReadiness' => $showDeploymentDetails ? $deploymentReadiness->evaluate() : null,
            'routerOsPushScripts' => $routerOsPushScripts,
            'pushReadinessResults' => $pushReadinessResults,
            'pushFieldTrialSummaries' => $pushFieldTrialSummaries,
            'continuousMonitoringAllowed' => $planLimits->canUseContinuousMonitoring($request->user()->account),
            'alertsAllowed' => $planLimits->canUseAlerts($request->user()->account),
        ]);
    }

    public function edit(Request $request, Site $site, RolePermissionService $permissions): View
    {
        $this->authorizeSite($request, $site);
        $permissions->ensureCanManageOperationalData($request->user());

        return view('sites.edit', ['site' => $site]);
    }

    public function update(Request $request, Site $site, RolePermissionService $permissions, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeSite($request, $site);
        $permissions->ensureCanManageOperationalData($request->user());

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'status' => ['required', 'string', 'in:active,inactive,suspended'],
        ]);

        $old = $site->only(array_keys($validated));
        $site->update($validated);
        $audit->record('site.updated', $site, $old, $site->only(array_keys($validated)));

        return redirect()
            ->route('sites.show', $site)
            ->with('success', 'Site updated successfully.');
    }

    public function destroy(Request $request, Site $site, RolePermissionService $permissions, NetworkAssetRemoval $removal): RedirectResponse
    {
        $this->authorizeSite($request, $site);
        $permissions->ensureCanManageOperationalData($request->user());

        if ($reason = $removal->deleteSite($site)) {
            return redirect()->route('sites.edit', $site)->with('error', $reason);
        }

        return redirect()
            ->route('sites.index')
            ->with('success', 'Site deleted successfully.');
    }

    public function updatePushFieldTrial(
        Request $request,
        Site $site,
        MikrotikDevice $mikrotikDevice,
        PushMonitoringFieldTrialService $fieldTrials,
        RolePermissionService $permissions
    ): RedirectResponse {
        $this->authorizeSite($request, $site);
        $this->authorizeDevice($site, $mikrotikDevice);
        $permissions->ensureCanManageOperationalData($request->user());

        $validated = $request->validate([
            'trial_action' => ['required', 'string', 'in:create,reset,preflight,heartbeat,full_snapshot,rollback,complete,notes,checklist'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'checklist_key' => ['nullable', 'string', 'max:80'],
            'checklist_complete' => ['nullable', 'boolean'],
        ]);

        $trial = match ($validated['trial_action']) {
            'create', 'reset' => $fieldTrials->reset($mikrotikDevice),
            default => $fieldTrials->latestOrCreate($mikrotikDevice),
        };

        $message = match ($validated['trial_action']) {
            'create', 'reset' => 'Push monitoring field trial record prepared.',
            'preflight' => 'Field trial preflight marked reviewed.',
            'heartbeat' => 'Heartbeat verification checked against local snapshots.',
            'full_snapshot' => 'Full snapshot verification checked against local snapshots.',
            'rollback' => 'Field trial marked rolled back locally.',
            'complete' => 'Field trial marked completed locally.',
            'notes' => 'Field trial notes saved.',
            'checklist' => 'Field trial checklist updated.',
        };

        match ($validated['trial_action']) {
            'preflight' => $fieldTrials->markPreflightReviewed($trial),
            'heartbeat' => $fieldTrials->recordHeartbeatVerification($trial),
            'full_snapshot' => $fieldTrials->recordFullSnapshotVerification($trial),
            'rollback' => $fieldTrials->markRolledBack($trial, $validated['notes'] ?? null),
            'complete' => $fieldTrials->markCompleted($trial, $validated['notes'] ?? null),
            'notes' => $fieldTrials->updateNotes($trial, $validated['notes'] ?? null),
            'checklist' => $fieldTrials->setChecklistItem(
                $trial,
                (string) ($validated['checklist_key'] ?? ''),
                (bool) ($validated['checklist_complete'] ?? false)
            ),
            default => $trial,
        };

        return redirect()
            ->route('sites.show', $site)
            ->with('success', $message);
    }

    public function updateFaultNotificationRule(Request $request, Site $site, RolePermissionService $permissions): RedirectResponse
    {
        $this->authorizeSite($request, $site);
        $permissions->ensureCanManageOperationalData($request->user());

        if (! app(PlanLimitService::class)->canUseAlerts($request->user()->account)) {
            return back()->with('error', 'Your current plan does not include alerts. Open Billing to upgrade.');
        }

        $validated = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'min_severity' => ['required', 'in:' . implode(',', FaultAlertService::SEVERITIES)],
            'cooldown_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'notify_resolved' => ['nullable', 'boolean'],
            'channels' => ['nullable', 'array'],
            'channels.*' => ['in:' . implode(',', FaultAlertService::CHANNELS)],
            'scopes' => ['nullable', 'array'],
            'scopes.*' => ['in:' . implode(',', FaultAlertService::SCOPES)],
        ]);

        FaultNotificationRule::updateOrCreate(
            [
                'account_id' => $request->user()->account_id,
                'site_id' => $site->id,
                'mikrotik_device_id' => null,
            ],
            [
                'name' => 'Site fault alert rule',
                'enabled' => (bool) ($validated['enabled'] ?? false),
                'min_severity' => $validated['min_severity'],
                'cooldown_minutes' => (int) $validated['cooldown_minutes'],
                'notify_resolved' => (bool) ($validated['notify_resolved'] ?? false),
                'channels_json' => array_values($validated['channels'] ?? ['in_app']),
                'scopes_json' => array_values($validated['scopes'] ?? []),
            ]
        );

        return redirect()
            ->route('sites.show', $site)
            ->with('success', 'Fault alert rule updated.');
    }

    private function authorizeSite(Request $request, Site $site): void
    {
        abort_unless(
            $site->account_id === $request->user()->account_id,
            403
        );
    }

    private function authorizeDevice(Site $site, MikrotikDevice $mikrotikDevice): void
    {
        abort_unless(
            $mikrotikDevice->site_id === $site->id && $mikrotikDevice->account_id === $site->account_id,
            403
        );
    }
}
