<?php

namespace App\Http\Controllers;

use App\Models\AccessPoint;
use App\Models\Chain;
use App\Models\Event;
use App\Models\MikrotikDevice;
use App\Models\Site;
use App\Services\FaultDetectionService;
use App\Services\RolePermissionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ChainController extends Controller
{
    public function index(Request $request): View
    {
        $site = null;

        $chains = Chain::where('account_id', $request->user()->account_id)
            ->with(['site', 'mikrotikDevice'])
            ->withCount('nodes')
            ->latest();

        if ($request->filled('site')) {
            $site = $this->authorizeSite($request, $request->integer('site'));
            $chains->where('site_id', $site->id);
        }

        return view('chains.index', [
            'chains' => $chains->latest('id')->paginate(config('monitoring.per_page'))->withQueryString(),
            'site' => $site,
        ]);
    }

    public function create(Request $request, RolePermissionService $permissions): View
    {
        $permissions->ensureCanRunOperationalActions($request->user());

        return view('chains.create', $this->formData($request));
    }

    public function store(Request $request, RolePermissionService $permissions): RedirectResponse
    {
        $permissions->ensureCanRunOperationalActions($request->user());

        $validated = $this->validateChain($request);
        $site = $this->authorizeSite($request, (int) $validated['site_id']);
        $mikrotikDevice = $this->authorizeMikrotikDevice($request, $site, (int) $validated['mikrotik_device_id']);

        $chain = Chain::create([
            'account_id' => $request->user()->account_id,
            'site_id' => $site->id,
            'mikrotik_device_id' => $mikrotikDevice->id,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'],
            'sort_order' => Chain::where('account_id', $request->user()->account_id)->max('sort_order') + 1,
        ]);

        return redirect()
            ->route('chains.show', $chain)
            ->with('success', 'Chain created successfully.');
    }

    public function show(Request $request, Chain $chain): View
    {
        $this->authorizeChain($request, $chain);

        $chain->load([
            'site',
            'mikrotikDevice',
            'nodes.accessPoint',
            'latestFaultDetection.firstMissingAp',
            'latestFaultDetection.lastWorkingAp',
        ]);

        $availableAccessPoints = $chain->site->accessPoints()
            ->where('account_id', $request->user()->account_id)
            ->confirmed()
            ->whereNotIn('id', $chain->nodes->pluck('access_point_id'))
            ->orderBy('name')
            ->get();

        $latestFaultDetection = $chain->latestFaultDetection;
        $affectedAccessPoints = collect();

        if ($latestFaultDetection && $latestFaultDetection->affected_ap_ids_json) {
            $affectedAccessPoints = AccessPoint::where('account_id', $request->user()->account_id)
                ->whereIn('id', $latestFaultDetection->affected_ap_ids_json)
                ->orderBy('name')
                ->get();
        }

        return view('chains.show', [
            'chain' => $chain,
            'availableAccessPoints' => $availableAccessPoints,
            'latestFaultDetection' => $latestFaultDetection,
            'affectedAccessPoints' => $affectedAccessPoints,
        ]);
    }

    public function faultCheck(Request $request, Chain $chain, FaultDetectionService $faultDetectionService, RolePermissionService $permissions): RedirectResponse
    {
        $permissions->ensureCanRunOperationalActions($request->user());
        $this->authorizeChain($request, $chain);

        if ($chain->nodes()->count() === 0) {
            return back()->with('error', 'Add confirmed APs to this chain before running a fault check.');
        }

        $faultDetection = $faultDetectionService->detectForLatestScan($chain);

        if (! $faultDetection) {
            return back()->with('error', 'No successful scan found for this chain yet. Run Scan for APs first.');
        }

        Event::log(
            $chain->account_id,
            $chain->site_id,
            'fault_check_completed',
            'info',
            'Fault check completed',
            'Manual fault check completed for ' . $chain->name . '.',
            $chain->mikrotik_device_id,
            'FaultDetection',
            $faultDetection->id
        );

        return back()->with('success', 'Fault check completed successfully.');
    }

    public function edit(Request $request, Chain $chain, RolePermissionService $permissions): View
    {
        $permissions->ensureCanRunOperationalActions($request->user());
        $this->authorizeChain($request, $chain);

        return view('chains.edit', array_merge($this->formData($request), [
            'chain' => $chain,
        ]));
    }

    public function update(Request $request, Chain $chain, RolePermissionService $permissions): RedirectResponse
    {
        $permissions->ensureCanRunOperationalActions($request->user());
        $this->authorizeChain($request, $chain);

        $validated = $this->validateChain($request);
        $site = $this->authorizeSite($request, (int) $validated['site_id']);
        $mikrotikDevice = $this->authorizeMikrotikDevice($request, $site, (int) $validated['mikrotik_device_id']);

        $chain->update([
            'site_id' => $site->id,
            'mikrotik_device_id' => $mikrotikDevice->id,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'],
        ]);

        return redirect()
            ->route('chains.show', $chain)
            ->with('success', 'Chain updated successfully.');
    }

    private function formData(Request $request): array
    {
        $accountId = $request->user()->account_id;

        return [
            'sites' => Site::where('account_id', $accountId)->orderBy('name')->get(),
            'mikrotikDevices' => MikrotikDevice::where('account_id', $accountId)
                ->with('site')
                ->orderBy('name')
                ->get(),
            'statuses' => ['active', 'inactive'],
        ];
    }

    private function validateChain(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'site_id' => ['required', 'integer'],
            'mikrotik_device_id' => ['required', 'integer'],
            'description' => ['nullable', 'string'],
            'status' => ['required', 'string', 'in:active,inactive'],
        ]);
    }

    private function authorizeChain(Request $request, Chain $chain): void
    {
        abort_unless($chain->account_id === $request->user()->account_id, 403);
    }

    private function authorizeSite(Request $request, int $siteId): Site
    {
        return Site::where('account_id', $request->user()->account_id)->findOrFail($siteId);
    }

    private function authorizeMikrotikDevice(Request $request, Site $site, int $mikrotikDeviceId): MikrotikDevice
    {
        return MikrotikDevice::where('account_id', $request->user()->account_id)
            ->where('site_id', $site->id)
            ->findOrFail($mikrotikDeviceId);
    }
}
