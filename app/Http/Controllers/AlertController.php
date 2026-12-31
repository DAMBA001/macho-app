<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Services\AlertService;
use App\Services\RolePermissionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AlertController extends Controller
{
    public function index(Request $request, AlertService $alerts): View
    {
        $account = $request->user()->account;

        return view('alerts.index', [
            'alerts' => $alerts->paginatedAlerts($account, config('monitoring.per_page')),
            'alertStats' => $alerts->stats($account),
            'unreadCount' => $alerts->unreadCount($account),
        ]);
    }

    public function markRead(Request $request, Event $alert, AlertService $alerts, RolePermissionService $permissions): RedirectResponse
    {
        $permissions->ensureCanRunOperationalActions($request->user());
        $this->authorizeAlert($request, $alert);
        $alerts->markRead($alert);

        return back()->with('success', 'Alert marked as read.');
    }

    public function markAllRead(Request $request, AlertService $alerts, RolePermissionService $permissions): RedirectResponse
    {
        $permissions->ensureCanRunOperationalActions($request->user());
        $alerts->markAllRead($request->user()->account);

        return back()->with('success', 'All alerts marked as read.');
    }

    private function authorizeAlert(Request $request, Event $alert): void
    {
        abort_unless(
            $alert->account_id === $request->user()->account_id && $alert->is_alert,
            403
        );
    }
}
