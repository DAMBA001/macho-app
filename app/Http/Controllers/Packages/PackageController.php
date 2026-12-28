<?php

namespace App\Http\Controllers\Packages;

use App\Enums\DurationUnit;
use App\Enums\PackageStatus;
use App\Enums\PackageType;
use App\Http\Controllers\Controller;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Services\Packages\PackageService;
use App\Services\Packages\PackageUnits;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PackageController extends Controller
{
    public function __construct(
        private readonly PackageService $packages,
        private readonly TenantContext $tenant,
    ) {}

    public function index(Request $request): View
    {
        [$type, $status] = $this->filters($request);

        $counts = Package::query()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return view('packages.index', [
            'packages' => $this->packages->listing($type, $status)
                ->with('routers:mikrotik_devices.id,mikrotik_devices.name')
                ->withCount('subscribers')
                ->paginate(25)
                ->withQueryString(),
            'filters' => array_filter(['type' => $type?->value, 'status' => $status?->value]),
            'counts' => $counts,
            'archivedCount' => Package::onlyTrashed()->count(),
        ]);
    }

    public function archived(): View
    {
        return view('packages.archived', [
            'packages' => Package::onlyTrashed()->withCount('subscribers')->latest('deleted_at')->orderByDesc('id')->paginate(25),
            'timezone' => $this->tenant->account()->timezone,
        ]);
    }

    public function create(): View
    {
        return view('packages.create', $this->formData(new Package([
            'type' => PackageType::Hotspot,
            'status' => PackageStatus::Live,
            'duration_value' => 1,
            'duration_unit' => DurationUnit::Day,
            'device_limit' => 1,
        ])));
    }

    public function store(PackageRequest $request): RedirectResponse
    {
        $package = $this->packages->create($request->packageAttributes(), $request->routerIds());

        return redirect()->route('packages.index')->with('success', "{$package->name} was created.");
    }

    public function edit(Package $package): View
    {
        $this->ensureEditable($package);

        return view('packages.edit', $this->formData($package));
    }

    public function update(PackageRequest $request, Package $package): RedirectResponse
    {
        $package = $this->packages->update($package, $request->packageAttributes(), $request->routerIds());

        return redirect()->route('packages.index')->with('success', "{$package->name} was updated.");
    }

    public function status(Request $request, Package $package): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', 'string', Rule::enum(PackageStatus::class)]]);
        $status = PackageStatus::from($data['status']);
        $this->packages->changeStatus($package, $status);

        return $this->backToList($request)->with('success', "{$package->name} is now ".PackageUnits::statusLabel($status).'.');
    }

    public function move(Request $request, Package $package): RedirectResponse
    {
        $data = $request->validate(['direction' => ['required', 'in:up,down']]);
        [$type, $status] = $this->filters($request);
        $this->packages->move($package, $data['direction'], $type, $status);

        return $this->backToList($request);
    }

    public function confirmArchive(Package $package): View
    {
        return view('packages.archive', [
            'package' => $package->loadCount('subscribers'),
        ]);
    }

    public function destroy(Package $package): RedirectResponse
    {
        $this->packages->archive($package);

        return redirect()->route('packages.index')->with('success', "{$package->name} was archived.");
    }

    public function restore(Package $package): RedirectResponse
    {
        abort_unless($package->trashed(), 404);
        $this->packages->restore($package);

        return redirect()->route('packages.index')->with('success', "{$package->name} was restored.");
    }

    private function ensureEditable(Package $package): void
    {
        abort_unless(in_array($package->type, PackageUnits::types(), true), 404);
    }

    /** @return array{0: ?PackageType, 1: ?PackageStatus} */
    private function filters(Request $request): array
    {
        $type = $request->query('type');
        $status = $request->query('status');

        return [
            is_string($type) ? PackageType::tryFrom($type) : null,
            is_string($status) ? PackageStatus::tryFrom($status) : null,
        ];
    }

    private function backToList(Request $request): RedirectResponse
    {
        [$type, $status] = $this->filters($request);
        $page = filter_var($request->query('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return redirect()->route('packages.index', array_filter([
            'type' => $type?->value,
            'status' => $status?->value,
            'page' => $page && $page > 1 ? $page : null,
        ]));
    }

    private function formData(Package $package): array
    {
        $currency = $this->tenant->account()->currency;
        $speedFields = ['download', 'upload', 'burst_download', 'burst_upload', 'burst_threshold_download', 'burst_threshold_upload', 'fup_download', 'fup_upload'];
        $speedUnit = PackageUnits::bestUnit(array_map(fn (string $field) => $package->getAttribute($field.'_kbps'), $speedFields), PackageUnits::SPEEDS, 'mbps');
        $dataUnit = PackageUnits::bestUnit([$package->data_cap_bytes], PackageUnits::DATA, 'gb');
        $fupUnit = PackageUnits::bestUnit([$package->fup_limit_bytes], PackageUnits::DATA, 'gb');
        $grace = (int) $package->grace_minutes;
        $graceUnit = PackageUnits::graceUnit($grace);

        $values = [
            'name' => $package->name,
            'description' => $package->description,
            'type' => $package->type->value,
            'status' => $package->status->value,
            'price' => $package->exists && $package->currency === $currency ? $package->price()->toDecimal() : null,
            'duration_value' => $package->duration_value,
            'duration_unit' => $package->duration_unit->value,
            'speed_unit' => $speedUnit,
            'burst_enabled' => PackageUnits::hasBurst($package),
            'burst_seconds' => $package->burst_seconds,
            'data_cap' => $package->data_cap_bytes === null ? null : PackageUnits::toInput($package->data_cap_bytes, $dataUnit, PackageUnits::DATA),
            'data_cap_unit' => $dataUnit,
            'device_limit' => $package->device_limit,
            'grace' => $grace > 0 ? intdiv($grace, PackageUnits::GRACE[$graceUnit]['factor']) : null,
            'grace_unit' => $graceUnit,
            'fup_enabled' => $package->hasFairUse(),
            'fup_limit' => $package->fup_limit_bytes === null ? null : PackageUnits::toInput($package->fup_limit_bytes, $fupUnit, PackageUnits::DATA),
            'fup_limit_unit' => $fupUnit,
            'fup_action' => $package->hasFairUse() ? $package->fup_action : Package::FUP_THROTTLE,
            'router_ids' => $package->exists ? $package->routers()->pluck('mikrotik_devices.id')->map(fn ($id) => (int) $id)->all() : [],
        ];

        foreach ($speedFields as $field) {
            $kbps = $package->getAttribute($field.'_kbps');
            $values[$field] = $kbps === null ? null : PackageUnits::toInput($kbps, $speedUnit, PackageUnits::SPEEDS);
        }

        return [
            'package' => $package,
            'values' => $values,
            'currency' => $currency,
            'routers' => MikrotikDevice::query()->with('site:id,name')->orderBy('name')->get(['id', 'name', 'site_id']),
        ];
    }
}
