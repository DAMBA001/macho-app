<?php

namespace App\Http\Controllers;

use App\Models\AccessPoint;
use App\Models\Chain;
use App\Models\Event;
use App\Models\FaultDetection;
use App\Models\ScanResult;
use App\Models\Site;
use App\Support\CsvCell;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\View\View;

class ReportController extends Controller
{
    public function index(): View
    {
        return view('reports.index');
    }

    public function accessPoints(Request $request): View
    {
        return view('reports.access-points', [
            'accessPoints' => $this->accessPointQuery($request)->paginate(config('monitoring.per_page')),
        ]);
    }

    public function scans(Request $request): View
    {
        return view('reports.scans', [
            'scanResults' => $this->scanQuery($request)->paginate(config('monitoring.per_page')),
        ]);
    }

    public function faults(Request $request): View
    {
        return view('reports.faults', [
            'faultDetections' => $this->faultQuery($request)->paginate(config('monitoring.per_page')),
        ]);
    }

    public function siteHealth(Request $request): View
    {
        $accountId = $request->user()->account_id;

        $sites = Site::where('account_id', $accountId)
            ->withCount([
                'mikrotikDevices',
                'accessPoints as confirmed_access_points_count' => fn ($query) => $query->where('confirmed', true),
                'chains',
            ])
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(config('monitoring.per_page'));
        $siteIds = $sites->pluck('id');

        $latestScans = ScanResult::where('account_id', $accountId)
            ->whereIn('site_id', $siteIds)
            ->selectRaw('site_id, max(started_at) as latest_scan_at')
            ->groupBy('site_id')
            ->pluck('latest_scan_at', 'site_id');

        $openFaultCounts = FaultDetection::where('account_id', $accountId)
            ->whereIn('site_id', $siteIds)
            ->where('status', 'open')
            ->selectRaw('site_id, count(*) as faults_count')
            ->groupBy('site_id')
            ->pluck('faults_count', 'site_id');

        $unreadAlertCounts = Event::where('account_id', $accountId)
            ->whereIn('site_id', $siteIds)
            ->where('is_alert', true)
            ->whereNull('read_at')
            ->selectRaw('site_id, count(*) as alerts_count')
            ->groupBy('site_id')
            ->pluck('alerts_count', 'site_id');

        return view('reports.site-health', [
            'sites' => $sites,
            'latestScans' => $latestScans,
            'openFaultCounts' => $openFaultCounts,
            'unreadAlertCounts' => $unreadAlertCounts,
        ]);
    }

    public function chainMaps(Request $request): View
    {
        $chains = Chain::where('account_id', $request->user()->account_id)
            ->with([
                'site',
                'mikrotikDevice',
                'nodes.accessPoint',
                'latestFaultDetection.firstMissingAp',
            ])
            ->orderBy('site_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate(config('monitoring.per_page'));

        return view('reports.chain-maps', [
            'chains' => $chains,
        ]);
    }

    public function accessPointsCsv(Request $request): StreamedResponse
    {
        return $this->csv('access-points-report.csv', [
            'AP name',
            'MAC',
            'Vendor',
            'Site',
            'Source MikroTik',
            'Status',
            'Location',
            'First seen',
            'Last seen',
        ], $this->accessPointQuery($request)->lazy(500)->map(fn (AccessPoint $accessPoint) => [
            $accessPoint->name,
            $accessPoint->mac_address,
            $accessPoint->vendor,
            $accessPoint->site?->name,
            $accessPoint->mikrotikDevice?->name,
            $accessPoint->status,
            $accessPoint->location,
            $accessPoint->first_seen_at?->format('Y-m-d H:i:s'),
            $accessPoint->last_seen_at?->format('Y-m-d H:i:s'),
        ]));
    }

    public function scansCsv(Request $request): StreamedResponse
    {
        return $this->csv('scan-history-report.csv', [
            'Scan ID',
            'Site',
            'MikroTik',
            'Scan type',
            'Status',
            'Detected devices',
            'Likely APs',
            'Faults',
            'Started',
            'Finished',
        ], $this->scanQuery($request)->lazy(500)->map(fn (ScanResult $scanResult) => [
            $scanResult->id,
            $scanResult->site?->name,
            $scanResult->mikrotikDevice?->name,
            $scanResult->scan_type,
            $scanResult->scan_status,
            $scanResult->detected_devices_count,
            $scanResult->likely_aps_count,
            $scanResult->fault_detections_count,
            $scanResult->started_at?->format('Y-m-d H:i:s'),
            $scanResult->finished_at?->format('Y-m-d H:i:s'),
        ]));
    }

    public function faultsCsv(Request $request): StreamedResponse
    {
        return $this->csv('fault-report.csv', [
            'Site',
            'Chain',
            'Severity',
            'Status',
            'Last working AP',
            'First missing AP',
            'Affected AP count',
            'Suggested action',
            'Created',
        ], $this->faultQuery($request)->lazy(500)->map(fn (FaultDetection $faultDetection) => [
            $faultDetection->site?->name,
            $faultDetection->chain?->name,
            $faultDetection->severity,
            $faultDetection->status,
            $faultDetection->lastWorkingAp?->name,
            $faultDetection->firstMissingAp?->name,
            $faultDetection->affectedApCount(),
            $faultDetection->suggested_action,
            $faultDetection->created_at?->format('Y-m-d H:i:s'),
        ]));
    }

    private function accessPointQuery(Request $request)
    {
        return AccessPoint::where('account_id', $request->user()->account_id)
            ->where('confirmed', true)
            ->with(['site', 'mikrotikDevice'])
            ->orderBy('name')
            ->orderBy('id');
    }

    private function scanQuery(Request $request)
    {
        return ScanResult::where('account_id', $request->user()->account_id)
            ->with(['site', 'mikrotikDevice'])
            ->withCount([
                'detectedDevices',
                'detectedDevices as likely_aps_count' => fn ($query) => $query->where('device_category', 'likely_ap'),
                'faultDetections' => fn ($query) => $query->where('fault_type', '!=', 'healthy'),
            ])
            ->latest()
            ->latest('id');
    }

    private function faultQuery(Request $request)
    {
        return FaultDetection::where('account_id', $request->user()->account_id)
            ->with(['site', 'chain', 'lastWorkingAp', 'firstMissingAp'])
            ->latest()
            ->latest('id');
    }

    private function csv(string $filename, array $headers, $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, CsvCell::row($headers), escape: '');

            foreach ($rows as $row) {
                fputcsv($handle, CsvCell::row($row), escape: '');
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
        ]);
    }
}
