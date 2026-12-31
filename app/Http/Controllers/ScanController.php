<?php

namespace App\Http\Controllers;

use App\Models\ScanResult;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ScanController extends Controller
{
    public function index(Request $request): View
    {
        $scanResults = ScanResult::where('account_id', $request->user()->account_id)
            ->with(['site', 'mikrotikDevice'])
            ->withCount([
                'detectedDevices',
                'detectedDevices as likely_aps_count' => function ($query) {
                    $query->where('device_category', 'likely_ap');
                },
                'faultDetections' => fn ($query) => $query->where('fault_type', '!=', 'healthy'),
            ])
            ->latest()
            ->latest('id')
            ->paginate(config('monitoring.per_page'));

        return view('scans.index', [
            'scanResults' => $scanResults,
        ]);
    }
}
