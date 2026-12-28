<?php

namespace App\Http\Controllers\Subscribers;

use App\Contracts\SubscriberService;
use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Enums\SubscriberType;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Models\Site;
use App\Models\Subscriber;
use App\Services\Subscribers\SubscriberPackages;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SubscriberController extends Controller
{
    private const TYPES = [SubscriberType::Pppoe, SubscriberType::Hotspot];

    public function __construct(
        private readonly SubscriberService $subscribers,
        private readonly SubscriberPackages $packages,
        private readonly TenantContext $tenant,
    ) {}

    public function index(Request $request): View
    {
        $account = $this->tenant->account();

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::enum(SubscriberType::class)],
            'status' => ['nullable', Rule::enum(SubscriberStatus::class)],
            'package_id' => ['nullable', 'integer', $this->owned('packages', $account)],
            'mikrotik_device_id' => ['nullable', 'integer', $this->owned('mikrotik_devices', $account)],
        ]);

        $query = Subscriber::query()->with(['package', 'router']);

        foreach (['type', 'status', 'package_id', 'mikrotik_device_id'] as $field) {
            if (filled($filters[$field] ?? null)) {
                $query->where($field, $filters[$field]);
            }
        }

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($search)).'%';

            $query->where(function ($query) use ($term, $search) {
                foreach (['name', 'username', 'account_number', 'phone', 'email'] as $column) {
                    $query->orWhereRaw("LOWER({$column}) LIKE ? ESCAPE '!'", [$term]);
                }

                $digits = preg_replace('/\D/', '', $search);
                if (strlen($digits) >= 6 && preg_match('/^[\d\s\-+()]+$/', $search)) {
                    $query->orWhere('phone', 'like', '%'.ltrim($digits, '0').'%');
                }
            });
        }

        return view('subscribers.index', [
            'subscribers' => $query->latest('id')->paginate((int) config('subscribers.per_page'))->withQueryString(),
            'filters' => $filters,
            'types' => Subscriber::query()->where('type', SubscriberType::Binding->value)->exists()
                ? SubscriberType::cases()
                : self::TYPES,
            'statuses' => SubscriberStatus::cases(),
            'packages' => Package::withTrashed()->orderBy('name')->get(['id', 'name', 'deleted_at']),
            'routers' => MikrotikDevice::query()->orderBy('name')->get(['id', 'name']),
            'timezone' => $this->timezone($account),
        ]);
    }

    public function create(): View
    {
        return view('subscribers.create', $this->formData(null));
    }

    public function store(Request $request): RedirectResponse
    {
        $subscriber = $this->subscribers->create($this->validated($request, null));

        return redirect()->route('subscribers.show', $subscriber)
            ->with('success', "Subscriber {$subscriber->account_number} created.");
    }

    public function show(Request $request, Subscriber $subscriber): View
    {
        $subscriber->load(['package', 'router', 'site']);

        $canViewCredentials = $request->user()->can(Permission::SubscribersViewCredentials->value);

        return view('subscribers.show', [
            'subscriber' => $subscriber,
            'extensions' => $subscriber->extensions()
                ->with(['user', 'package'])
                ->latest('created_at')
                ->latest('id')
                ->limit((int) config('subscribers.recent_extensions'))
                ->get(),
            'credentials' => $canViewCredentials ? ['password' => $subscriber->access_password] : null,
            'timezone' => $this->timezone($this->tenant->account()),
        ]);
    }

    public function edit(Subscriber $subscriber): View
    {
        return view('subscribers.edit', $this->formData($subscriber));
    }

    public function update(Request $request, Subscriber $subscriber): RedirectResponse
    {
        $this->subscribers->update($subscriber, $this->validated($request, $subscriber));

        return redirect()->route('subscribers.show', $subscriber)->with('success', 'Subscriber updated.');
    }

    public function changeExpiry(Request $request, Subscriber $subscriber): RedirectResponse
    {
        $data = $request->validate([
            'no_expiry' => ['sometimes', 'boolean'],
            'expires_at' => ['exclude_if:no_expiry,1', 'required', 'date_format:Y-m-d\TH:i', 'after:2000-01-01', 'before:2100-01-01'],
            'note' => ['required', 'string', 'max:255'],
        ], [
            'note.required' => 'Give a reason for the expiry change.',
        ]);

        $expiresAt = $request->boolean('no_expiry')
            ? null
            : CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $data['expires_at'], $this->timezone($this->tenant->account()));

        $this->subscribers->changeExpiry($subscriber, $expiresAt, $data['note']);

        return redirect()->route('subscribers.show', $subscriber)->with('success', 'Expiry updated.');
    }

    private function validated(Request $request, ?Subscriber $subscriber): array
    {
        $account = $this->tenant->account();
        $types = array_map(fn (SubscriberType $type) => $type->value, $this->typesFor($subscriber));

        $rules = [
            'type' => ['required', Rule::in($types)],
            'name' => ['required', 'string', 'max:255'],
            'username' => [$subscriber ? 'required' : 'nullable', 'string', 'max:128'],
            'phone' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'package_id' => ['nullable', 'integer', $this->owned('packages', $account)],
            'site_id' => ['nullable', 'integer', $this->owned('sites', $account)],
            'mikrotik_device_id' => ['nullable', 'integer', $this->owned('mikrotik_devices', $account)],
        ];

        if ($subscriber === null || $request->user()->can(Permission::SubscribersViewCredentials->value)) {
            $rules['access_password'] = ['nullable', 'string', 'min:4', 'max:64'];
        }

        $data = $request->validate($rules);

        foreach (array_keys($rules) as $field) {
            $data[$field] ??= null;
        }

        return $data;
    }

    private function formData(?Subscriber $subscriber): array
    {
        $account = $this->tenant->account();
        $types = $this->typesFor($subscriber);

        $packages = $this->packages->assignable($account->id)
            ->filter(fn (Package $package) => collect($types)->contains(fn (SubscriberType $type) => $package->supports($type)))
            ->values();

        $current = $subscriber?->package;

        if ($current !== null && ! $packages->contains('id', $current->id)) {
            $packages->prepend($current->load('routers'));
        }

        $options = $packages->map(fn (Package $package) => [
            'id' => (string) $package->id,
            'label' => $package->name.($package->trashed() ? ' (archived)' : '').' · '.$package->price()->format().' / '.$package->duration_value.' '.Str::plural($package->duration_unit->value, $package->duration_value),
            'types' => $this->packages->isAssignable($package) ? $this->packages->supportedTypes($package) : [],
            'routers' => $package->routers->map(fn (MikrotikDevice $router) => (string) $router->id)->values()->all(),
        ])->all();

        return [
            'subscriber' => $subscriber,
            'types' => $types,
            'packageOptions' => $options,
            'routers' => MikrotikDevice::query()->orderBy('name')->get(['id', 'name', 'site_id']),
            'sites' => Site::query()->orderBy('name')->get(['id', 'name']),
            'callingCode' => config('subscribers.calling_codes.'.strtoupper((string) $account->country_code)),
        ];
    }

    /** @return list<SubscriberType> */
    private function typesFor(?Subscriber $subscriber): array
    {
        if ($subscriber !== null && ! in_array($subscriber->type, self::TYPES, true)) {
            return [$subscriber->type];
        }

        return self::TYPES;
    }

    private function owned(string $table, Account $account): mixed
    {
        return Rule::exists($table, 'id')->where('account_id', $account->id);
    }

    private function timezone(Account $account): string
    {
        return $account->timezone ?: config('billing.defaults.timezone');
    }
}
