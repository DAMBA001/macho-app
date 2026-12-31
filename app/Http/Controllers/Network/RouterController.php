<?php

namespace App\Http\Controllers\Network;

use App\Contracts\AuditLogger;
use App\Contracts\RouterProvisioner;
use App\Enums\RouterConnectionStatus;
use App\Http\Controllers\Controller;
use App\Models\MikrotikDevice;
use App\Models\RouterBackup;
use App\Models\RouterOperation;
use App\Models\Site;
use App\Services\Network\NetworkException;
use App\Services\Network\RouterEndpointValidator;
use App\Services\Network\RouterHealth;
use App\Services\Network\RouterStatusHistory;
use App\Services\NetworkAssetRemoval;
use App\Services\PlanLimitService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RouterController extends Controller
{
    public function index(Request $request, PlanLimitService $limits, RouterEndpointValidator $endpoints): View
    {
        $account = $request->user()->account;

        $routers = MikrotikDevice::query()
            ->with(['site', 'routerConnection'])
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(25);

        $online = MikrotikDevice::query()
            ->whereHas('routerConnection', fn ($query) => $query->where('status', RouterConnectionStatus::Online->value))
            ->count();
        $connected = MikrotikDevice::query()->has('routerConnection')->count();

        return view('network.index', [
            'routers' => $routers,
            'online' => $online,
            'connected' => $connected,
            'sites' => Site::query()->orderBy('name')->get(['id', 'name']),
            'canAdd' => $limits->canCreateMikrotik($account),
            'allowedPorts' => $endpoints->describePorts(),
        ]);
    }

    public function store(Request $request, RouterEndpointValidator $endpoints, PlanLimitService $limits, AuditLogger $audit): RedirectResponse
    {
        $account = $request->user()->account;
        $hasSites = Site::query()->exists();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'site_id' => [
                $hasSites ? 'required' : 'nullable',
                'integer',
                Rule::exists('sites', 'id')->where('account_id', $account->id),
            ],
            ...$endpoints->rules(),
        ]);

        if (! $limits->canCreateMikrotik($account)) {
            return back()->withInput()->with('error', 'You have reached your plan router limit. Upgrade from Billing to add more routers.');
        }

        if (! $hasSites && ! $limits->canCreateSite($account)) {
            return back()->withInput()->with('error', 'Your plan does not allow a site for this router.');
        }

        $router = DB::transaction(function () use ($account, $validated, $audit): MikrotikDevice {
            $siteId = $validated['site_id'] ?? Site::query()->create([
                'account_id' => $account->id,
                'name' => 'Main site',
                'status' => 'active',
            ])->id;

            $router = MikrotikDevice::query()->create([
                'account_id' => $account->id,
                'site_id' => $siteId,
                'name' => $validated['name'],
                'host' => $validated['host'],
                'ssh_port' => $validated['ssh_port'],
                'username' => 'admin',
                'connection_type' => 'ssh',
                'status' => 'pending',
            ]);

            $audit->record('router.created', $router, new: $router->only(['name', 'site_id', 'host', 'ssh_port']));

            return $router;
        });

        return redirect()->route('routers.show', $router)->with('success', 'Router added. Create a setup command to connect it.');
    }

    public function show(Request $request, MikrotikDevice $router, RouterHealth $health, RouterStatusHistory $history): Response
    {
        $router->load(['site', 'routerConnection']);
        $flash = $request->session()->get('router_setup_command');
        $setupCommand = is_array($flash) && ($flash['router'] ?? null) === $router->id
            ? Crypt::decryptString($flash['command'])
            : null;

        $response = response()->view('network.show', [
            'router' => $router,
            'connection' => $router->routerConnection,
            'setupCommand' => $setupCommand,
            'operations' => RouterOperation::query()
                ->where('mikrotik_device_id', $router->id)
                ->latest('id')
                ->limit(10)
                ->get(),
            'health' => $router->routerConnection ? $health->current($router->routerConnection) : ['reading' => null, 'error' => null],
            'history' => $history->recent($router),
            'backups' => $request->user()->can('routers.manage')
                ? RouterBackup::query()->where('mikrotik_device_id', $router->id)->latest('id')->limit(10)->get()
                : collect(),
            'timezone' => $request->user()->account->timezone ?: config('billing.defaults.timezone'),
        ]);

        if ($setupCommand !== null) {
            $response->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
        }

        return $response;
    }

    public function update(Request $request, MikrotikDevice $router, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $previous = $router->name;

        if ($previous !== $validated['name']) {
            $router->update(['name' => $validated['name']]);
            $audit->record('router.renamed', $router, old: ['name' => $previous], new: ['name' => $router->name]);
        }

        return redirect()->route('routers.show', $router)->with('success', 'Router renamed.');
    }

    public function destroy(MikrotikDevice $router, RouterProvisioner $provisioner, NetworkAssetRemoval $removal, AuditLogger $audit): RedirectResponse
    {
        if ($router->subscribers()->exists()) {
            return back()->with('error', 'Move the subscribers on this router before deleting it.');
        }

        if ($removal->limitsPackage([$router->id])) {
            return back()->with('error', 'Change the router limits of packages that are only available on this router before deleting it.');
        }

        try {
            if ($router->routerConnection !== null) {
                $provisioner->release($router->routerConnection);
            }
        } catch (NetworkException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $snapshot = $router->only(['name', 'site_id', 'host']);

        if (($reason = $removal->deleteGateway($router)) !== null) {
            return back()->with('error', $reason);
        }

        $audit->record('router.deleted', $router, old: $snapshot);

        return redirect()->route('routers.index')->with('success', 'Router deleted and its tunnel address released.');
    }
}
