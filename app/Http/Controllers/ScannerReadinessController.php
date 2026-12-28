<?php

namespace App\Http\Controllers;

use App\Models\MikrotikDevice;
use App\Services\RolePermissionService;
use App\Services\ScannerReadinessService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ScannerReadinessController extends Controller
{
    public function index(Request $request, RolePermissionService $permissions, ScannerReadinessService $readiness): View
    {
        $permissions->ensureCanManageOperationalData($request->user());

        $account = $request->user()->account;
        $showDeploymentDetails = (bool) $request->user()->is_platform_admin;
        $checks = $readiness->checks();

        if (! $showDeploymentDetails) {
            $checks = [
                'scanner_mode' => $checks['scanner_mode'],
                'available' => $checks['scanner_mode'] !== 'real'
                    || ($checks['python']['ok'] && $checks['paramiko']['ok'] && $checks['script_exists']
                        && $checks['command_list_matches_allowed'] && count($checks['forbidden_findings']) === 0),
                'allowed_commands' => $checks['allowed_commands'],
            ];
        }

        return view('scanner-readiness.index', [
            'checks' => $checks,
            'showDeploymentDetails' => $showDeploymentDetails,
            'gatewayCount' => $account
                ? MikrotikDevice::where('account_id', $account->id)->count()
                : 0,
        ]);
    }
}
