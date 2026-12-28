<?php

namespace App\Http\Controllers;

use App\Models\FaultDetection;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FaultController extends Controller
{
    public function index(Request $request): View
    {
        $faultDetections = FaultDetection::where('account_id', $request->user()->account_id)
            ->with(['site', 'chain', 'firstMissingAp'])
            ->latest()
            ->latest('id')
            ->paginate(config('monitoring.per_page'));

        return view('faults.index', [
            'faultDetections' => $faultDetections,
        ]);
    }
}
