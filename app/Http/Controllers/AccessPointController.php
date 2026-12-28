<?php

namespace App\Http\Controllers;

use App\Models\AccessPoint;
use App\Models\Site;
use App\Services\RolePermissionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AccessPointController extends Controller
{
    public function index(Request $request): View
    {
        $accountId = $request->user()->account_id;
        $site = null;

        $accessPoints = AccessPoint::query()
            ->where('account_id', $accountId)
            ->confirmed()
            ->with(['site', 'mikrotikDevice'])
            ->latest();

        if ($request->filled('site')) {
            $site = Site::where('account_id', $accountId)
                ->findOrFail($request->integer('site'));

            $accessPoints->where('site_id', $site->id);
        }

        $statusCounts = (clone $accessPoints)->reorder()->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return view('access-points.index', [
            'accessPoints' => $accessPoints->latest('id')->paginate(config('monitoring.per_page'))->withQueryString(),
            'onlineCount' => (int) $statusCounts->get('online', 0),
            'downCount' => (int) $statusCounts->get('missing', 0) + (int) $statusCounts->get('offline', 0),
            'site' => $site,
        ]);
    }

    public function show(Request $request, AccessPoint $accessPoint): View
    {
        $this->authorizeAccessPoint($request, $accessPoint);

        $accessPoint->load(['site', 'mikrotikDevice', 'chainNode.chain']);

        return view('access-points.show', [
            'accessPoint' => $accessPoint,
        ]);
    }

    public function update(Request $request, AccessPoint $accessPoint, RolePermissionService $permissions): RedirectResponse
    {
        $permissions->ensureCanManageOperationalData($request->user());
        $this->authorizeAccessPoint($request, $accessPoint);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'status' => ['required', 'string', 'in:online,missing,offline,flapping,unknown,replaced'],
        ]);

        $accessPoint->update($validated);

        return redirect()
            ->route('access-points.show', $accessPoint)
            ->with('success', 'Access point updated successfully.');
    }

    private function authorizeAccessPoint(Request $request, AccessPoint $accessPoint): void
    {
        abort_unless(
            $accessPoint->account_id === $request->user()->account_id,
            403
        );
    }
}
