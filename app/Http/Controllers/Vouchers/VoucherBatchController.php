<?php

namespace App\Http\Controllers\Vouchers;

use App\Contracts\VoucherService;
use App\Data\VoucherBatchRequest;
use App\Enums\Permission;
use App\Enums\VoucherStatus;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Package;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Services\Vouchers\VoucherCodes;
use App\Services\Vouchers\VoucherInventory;
use App\Services\Vouchers\VoucherPackages;
use App\Support\Money;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class VoucherBatchController extends Controller
{
    use ResolvesVoucherWorkspace;

    private const STATES = [
        'available' => 'Has unused vouchers',
        'used_up' => 'No unused vouchers',
        'expired' => 'Expired',
    ];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly VoucherPackages $packages,
        private readonly VoucherCodes $codes,
    ) {}

    public function index(Request $request): View
    {
        $account = $this->tenant->account();

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'package_id' => ['bail', 'nullable', 'integer', 'min:1', 'max:999999999999999999', $this->owned('packages', $account)],
            'created_by' => ['bail', 'nullable', 'integer', 'min:1', 'max:999999999999999999', $this->owned('users', $account)],
            'state' => ['nullable', Rule::in(array_keys(self::STATES))],
        ]);

        $query = VoucherBatch::query();

        if (filled($search = trim((string) ($filters['q'] ?? '')))) {
            $query->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$this->like($search)]);
        }

        foreach (['package_id', 'created_by'] as $field) {
            if (filled($filters[$field] ?? null)) {
                $query->where($field, $filters[$field]);
            }
        }

        match ($filters['state'] ?? null) {
            'available' => $query->whereHas('vouchers', fn (Builder $vouchers) => $vouchers->usable()),
            'used_up' => $query->whereDoesntHave('vouchers', fn (Builder $vouchers) => $vouchers->usable()),
            'expired' => $query->where('expires_at', '<=', now()),
            default => null,
        };

        $currency = strtoupper($account->currency ?: config('billing.defaults.currency'));
        $redeemedValue = null;

        if ($request->user()->can(Permission::RevenueView->value)) {
            $value = Voucher::query()
                ->join('voucher_batches', 'voucher_batches.id', '=', 'vouchers.voucher_batch_id')
                ->where('vouchers.status', VoucherStatus::Redeemed->value)
                ->where('voucher_batches.currency', $currency)
                ->sum('voucher_batches.unit_price_minor');
            $redeemedValue = new Money((int) $value, $currency);
        }

        $creators = User::query()
            ->where('account_id', $account->id)
            ->whereIn('id', VoucherBatch::query()->whereNotNull('created_by')->select('created_by'))
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('vouchers.index', [
            'batches' => $query->with(['package', 'creator'])->withVoucherCounts()->latest('id')
                ->paginate((int) config('vouchers.per_page'))->withQueryString(),
            'filters' => $filters,
            'packages' => $this->filterPackages($account),
            'creators' => $creators,
            'states' => self::STATES,
            'summary' => [
                'unused' => Voucher::query()->withStatus(VoucherStatus::Unused)->count(),
                'redeemed' => Voucher::query()->withStatus(VoucherStatus::Redeemed)->count(),
                'expired' => Voucher::query()->withStatus(VoucherStatus::Expired)->count(),
                'redeemed_value' => $redeemedValue,
            ],
            'timezone' => $this->timezone($account),
        ]);
    }

    public function create(): View
    {
        $account = $this->tenant->account();

        return view('vouchers.create', [
            'packages' => $this->packages->issuable((int) $account->id),
            'maxBatch' => max(1, (int) config('vouchers.max_batch_size')),
            'minLength' => $this->codes->minLength(),
            'maxLength' => $this->codes->maxLength(),
            'defaultLength' => max($this->codes->minLength(), min($this->codes->maxLength(), (int) config('vouchers.default_code_length'))),
            'maxPrefix' => $this->codes->maxPrefixLength(),
            'timezone' => $this->timezone($account),
            'submissionToken' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request, VoucherService $vouchers): RedirectResponse
    {
        $account = $this->tenant->account();

        $data = $request->validate([
            'package_id' => ['bail', 'required', 'integer', 'min:1', 'max:999999999999999999', $this->owned('packages', $account)->whereNull('deleted_at')],
            'name' => ['nullable', 'string', 'max:255'],
            'quantity' => ['required', 'integer', 'min:1', 'max:'.max(1, (int) config('vouchers.max_batch_size'))],
            'code_type' => ['required', Rule::in(['alphanumeric', 'numeric'])],
            'length' => ['required', 'integer', 'min:'.$this->codes->minLength(), 'max:'.$this->codes->maxLength()],
            'prefix' => ['nullable', 'string', 'max:'.$this->codes->maxPrefixLength(), 'regex:/^[A-Za-z0-9]+$/'],
            'expires_at' => ['nullable', 'date_format:Y-m-d\TH:i', 'before:2100-01-01'],
            'submission_token' => ['nullable', 'uuid'],
        ], [
            'prefix.regex' => 'Use only letters and digits for the prefix.',
            'package_id.exists' => 'Choose an available package.',
        ]);

        $batchRequest = new VoucherBatchRequest(
            package: Package::query()->findOrFail($data['package_id']),
            quantity: (int) $data['quantity'],
            length: (int) $data['length'],
            prefix: $data['prefix'] ?? null,
            numericOnly: $data['code_type'] === 'numeric',
            expiresAt: filled($data['expires_at'] ?? null)
                ? CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $data['expires_at'], $this->timezone($account))->utc()
                : null,
            name: $data['name'] ?? null,
        );

        try {
            $batch = $this->once($account, $data['submission_token'] ?? null, fn () => $vouchers->generate($batchRequest));
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['quantity' => 'This batch is still being generated.']);
        }

        return redirect()->route('vouchers.batches.show', $batch)
            ->with('success', $batch->quantity.' '.Str::plural('voucher', $batch->quantity).' generated.');
    }

    public function show(Request $request, VoucherBatch $batch): View
    {
        $account = $this->tenant->account();
        $filters = $request->validate(['status' => ['nullable', Rule::enum(VoucherStatus::class)]]);

        $batch = VoucherBatch::query()->with(['package', 'creator'])->withVoucherCounts()->findOrFail($batch->id);

        $vouchers = $batch->vouchers()->with('subscriber');

        if (filled($filters['status'] ?? null)) {
            $vouchers->withStatus(VoucherStatus::from($filters['status']));
        }

        return view('vouchers.batch', [
            'batch' => $batch,
            'vouchers' => $vouchers->orderBy('id')->paginate((int) config('vouchers.per_page'))->withQueryString(),
            'filters' => $filters,
            'statuses' => VoucherStatus::cases(),
            'packageProblem' => $batch->package ? $this->packages->problem($batch->package) : null,
            'timezone' => $this->timezone($account),
        ]);
    }

    public function print(VoucherBatch $batch): View
    {
        $account = $this->tenant->account();
        $batch->load('package');

        return view('vouchers.print', [
            'account' => $account,
            'batch' => $batch,
            'vouchers' => $batch->vouchers()->usable()->orderBy('id')->get(),
            'timezone' => $this->timezone($account),
        ]);
    }

    public function destroy(VoucherBatch $batch, VoucherInventory $inventory): RedirectResponse
    {
        $inventory->deleteBatch($batch);

        return redirect()->route('vouchers.index')->with('success', 'Batch deleted.');
    }

    private function once(Account $account, ?string $token, callable $create): VoucherBatch
    {
        if ($token === null) {
            return $create();
        }

        $key = 'vouchers:submission:'.$account->id.':'.$token;

        return Cache::lock($key.':lock', 60)->block(10, function () use ($key, $create) {
            $id = Cache::get($key);

            if ($id !== null && ($existing = VoucherBatch::query()->find($id))) {
                return $existing;
            }

            $batch = $create();
            Cache::put($key, $batch->id, now()->addDay());

            return $batch;
        });
    }
}
