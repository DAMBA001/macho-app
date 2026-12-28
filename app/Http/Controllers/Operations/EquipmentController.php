<?php

namespace App\Http\Controllers\Operations;

use App\Enums\EquipmentStatus;
use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Equipment;
use App\Models\Site;
use App\Models\Subscriber;
use App\Services\Operations\EquipmentInventory;
use App\Services\Operations\OperationsWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class EquipmentController extends Controller
{
    private const DATE = ['date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'];

    private const ID = ['integer', 'min:1', 'max:999999999999999999'];

    public function __construct(
        private readonly OperationsWorkspace $workspace,
        private readonly EquipmentInventory $inventory,
    ) {}

    public function index(Request $request): View
    {
        $account = $this->workspace->account();
        $today = $this->workspace->today($account);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', 'string', 'max:24'],
            'status' => ['nullable', Rule::enum(EquipmentStatus::class)],
            'warranty' => ['nullable', Rule::in(['active', 'expiring', 'expired'])],
            'site_id' => ['nullable', ...self::ID, $this->owned('sites', $account)],
            'subscriber_id' => ['nullable', ...self::ID, $this->owned('subscribers', $account)],
        ]);

        $counts = Equipment::query()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return view('operations.equipment.index', [
            'items' => $this->inventory->filtered($filters, $today)->with(['subscriber', 'site'])
                ->latest('id')->paginate((int) config('operations.per_page'))->withQueryString(),
            'filters' => $filters,
            'subscriber' => filled($filters['subscriber_id'] ?? null) ? Subscriber::withTrashed()->find($filters['subscriber_id']) : null,
            'counts' => $counts->map(fn ($count) => (int) $count),
            'recoveryCount' => Equipment::query()->toRecover()->count(),
            'types' => config('operations.equipment.types'),
            'statuses' => EquipmentStatus::cases(),
            'sites' => $this->sites(),
            'today' => $today,
            'accessPointsUrl' => $this->accessPointsUrl($request),
        ]);
    }

    public function recovery(Request $request): View
    {
        $account = $this->workspace->account();

        return view('operations.equipment.recovery', [
            'items' => Equipment::query()->toRecover()->with(['subscriber', 'site'])
                ->orderBy('subscriber_id')->orderBy('id')
                ->paginate((int) config('operations.per_page')),
            'timezone' => $this->workspace->timezone($account),
        ]);
    }

    public function create(Request $request): View
    {
        $account = $this->workspace->account();

        $data = $request->validate([
            'subscriber_id' => ['nullable', ...self::ID, $this->owned('subscribers', $account)->whereNull('deleted_at')],
        ]);

        $subscriber = filled($data['subscriber_id'] ?? null) ? Subscriber::query()->find($data['subscriber_id']) : null;

        return view('operations.equipment.form', $this->formData($account, new Equipment([
            'currency' => $this->workspace->currency($account),
            'type' => 'router',
            'site_id' => $subscriber?->site_id,
        ])) + ['subscriber' => $subscriber]);
    }

    public function store(Request $request): RedirectResponse
    {
        $account = $this->workspace->account();
        $values = $this->validated($request, $account, null);
        $data = $request->validate([
            'subscriber_id' => ['nullable', ...self::ID, $this->owned('subscribers', $account)->whereNull('deleted_at')],
        ]);

        $equipment = $this->inventory->create($values);

        return redirect()->route('equipment.show', array_filter([
            'equipment' => $equipment->id,
            'subscriber_id' => $data['subscriber_id'] ?? null,
        ]))->with('success', 'Equipment added to the inventory.');
    }

    public function show(Request $request, Equipment $equipment): View
    {
        $account = $this->workspace->account();
        $equipment->load(['subscriber', 'site']);
        $canManage = $request->user()->can(Permission::EquipmentManage->value);

        $subscribers = collect();
        $suggested = null;

        if ($canManage && $equipment->canBeAssigned()) {
            $subscribers = Subscriber::query()
                ->where('status', '!=', SubscriberStatus::Blocked->value)
                ->orderBy('name')
                ->limit((int) config('operations.equipment.subscriber_suggestions'))
                ->get(['id', 'account_id', 'account_number', 'name']);

            $id = $request->query('subscriber_id');

            if (is_string($id) && preg_match('/^[0-9]{1,18}$/', $id)) {
                $suggested = Subscriber::query()->find($id);
            }
        }

        return view('operations.equipment.show', [
            'equipment' => $equipment,
            'history' => $this->inventory->history($equipment),
            'subscribers' => $subscribers,
            'suggested' => $suggested,
            'timezone' => $this->workspace->timezone($account),
            'today' => $this->workspace->today($account),
            'accessPointsUrl' => $this->accessPointsUrl($request),
        ]);
    }

    public function edit(Equipment $equipment): View
    {
        return view('operations.equipment.form', $this->formData($this->workspace->account(), $equipment) + ['subscriber' => null]);
    }

    public function update(Request $request, Equipment $equipment): RedirectResponse
    {
        $values = $this->validated($request, $this->workspace->account(), $equipment);

        $this->inventory->update($equipment, $values);

        return redirect()->route('equipment.show', $equipment)->with('success', 'Equipment updated.');
    }

    public function assign(Request $request, Equipment $equipment): RedirectResponse
    {
        $data = $request->validate([
            'account_number' => ['required', 'string', 'max:32'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [], ['account_number' => 'subscriber account number']);

        $subscriber = $this->inventory->subscriberByNumber($data['account_number']);
        $this->inventory->assign($equipment, $subscriber, $data['note'] ?? null);

        return redirect()->route('equipment.show', $equipment)->with('success', "Equipment assigned to {$subscriber->name}.");
    }

    public function returnToStock(Request $request, Equipment $equipment): RedirectResponse
    {
        $data = $request->validate([
            'condition' => ['required', Rule::in(array_map(fn (EquipmentStatus $status) => $status->value, EquipmentInventory::RETURN_STATUSES))],
            'note' => ['nullable', 'string', 'max:500'],
            'from' => ['nullable', Rule::in(['recovery'])],
        ]);

        try {
            $this->inventory->returnToStock($equipment, EquipmentStatus::from($data['condition']), $data['note'] ?? null);
        } catch (ValidationException $e) {
            return back()->with('error', $e->validator->errors()->first());
        }

        $target = ($data['from'] ?? null) === 'recovery' ? route('equipment.recovery') : route('equipment.show', $equipment);

        return redirect($target)->with('success', "Return of {$equipment->name} recorded.");
    }

    public function destroy(Equipment $equipment): RedirectResponse
    {
        try {
            $this->inventory->delete($equipment);
        } catch (ValidationException $e) {
            return redirect()->route('equipment.show', $equipment)->with('error', $e->validator->errors()->first());
        }

        return redirect()->route('equipment.index')->with('success', 'Equipment deleted.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Account $account, ?Equipment $equipment): array
    {
        $types = array_keys($this->types($equipment?->type));
        $statuses = array_map(fn (EquipmentStatus $status) => $status->value, EquipmentInventory::STOCK_STATUSES);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', Rule::in($types)],
            'status' => $equipment?->isAssigned() ? ['exclude'] : ['required', Rule::in($statuses)],
            'model' => ['nullable', 'string', 'max:255'],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'mac_address' => ['nullable', 'string', 'max:32'],
            'supplier' => ['nullable', 'string', 'max:255'],
            'purchased_on' => ['nullable', ...self::DATE],
            'warranty_ends_on' => ['nullable', ...self::DATE],
            'price' => ['nullable', 'string', 'max:24'],
            'paid' => ['nullable', 'string', 'max:24'],
            'site_id' => ['nullable', ...self::ID, $this->owned('sites', $account)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [], [
            'purchased_on' => 'purchase date',
            'warranty_ends_on' => 'warranty end',
            'paid' => 'amount paid',
            'mac_address' => 'MAC address',
            'site_id' => 'site',
        ]);

        $currency = $equipment?->currency ?? $this->workspace->currency($account);
        $text = function (string $key) use ($data): ?string {
            $value = trim((string) ($data[$key] ?? ''));

            return $value === '' ? null : $value;
        };

        $values = [
            'name' => trim($data['name']),
            'type' => $data['type'],
            'model' => $text('model'),
            'serial_number' => $text('serial_number'),
            'mac_address' => $text('mac_address'),
            'supplier' => $text('supplier'),
            'purchased_on' => $data['purchased_on'] ?? null,
            'warranty_ends_on' => $data['warranty_ends_on'] ?? null,
            'price_minor' => $this->workspace->money($data['price'] ?? null, $currency, 'price')->minor,
            'paid_minor' => $this->workspace->money($data['paid'] ?? null, $currency, 'paid')->minor,
            'site_id' => filled($data['site_id'] ?? null) ? (int) $data['site_id'] : null,
            'notes' => $text('notes'),
        ];

        if (isset($data['status'])) {
            $values['status'] = $data['status'];
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private function formData(Account $account, Equipment $equipment): array
    {
        return [
            'equipment' => $equipment,
            'currency' => $equipment->currency,
            'values' => [
                'name' => $equipment->name,
                'type' => $equipment->type,
                'status' => $equipment->status->value,
                'model' => $equipment->model,
                'serial_number' => $equipment->serial_number,
                'mac_address' => $equipment->mac_address,
                'supplier' => $equipment->supplier,
                'purchased_on' => $equipment->purchased_on?->toDateString(),
                'warranty_ends_on' => $equipment->warranty_ends_on?->toDateString(),
                'price' => $equipment->exists ? $equipment->price()->toDecimal() : '',
                'paid' => $equipment->exists ? $equipment->paid()->toDecimal() : '',
                'site_id' => $equipment->site_id,
                'notes' => $equipment->notes,
            ],
            'types' => $this->types($equipment->type),
            'statuses' => EquipmentInventory::STOCK_STATUSES,
            'sites' => $this->sites(),
        ];
    }

    /** @return array<string, string> */
    private function types(?string $current): array
    {
        $types = (array) config('operations.equipment.types');

        if (filled($current) && ! array_key_exists($current, $types)) {
            $types[$current] = OperationsWorkspace::label('equipment.types', $current);
        }

        return $types;
    }

    private function accessPointsUrl(Request $request): ?string
    {
        return Route::has('access-points.index') && $request->user()->can(Permission::RoutersView->value)
            ? route('access-points.index')
            : null;
    }

    private function sites()
    {
        return Site::query()->orderBy('name')->get(['id', 'account_id', 'name']);
    }

    private function owned(string $table, Account $account): Exists
    {
        return Rule::exists($table, 'id')->where('account_id', $account->id);
    }
}
