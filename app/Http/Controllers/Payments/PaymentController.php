<?php

namespace App\Http\Controllers\Payments;

use App\Contracts\PaymentService;
use App\Data\PaymentRequest;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Enums\SubscriberType;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Services\Payments\GatewayException;
use App\Services\Payments\GatewayRegistry;
use App\Services\Payments\PaymentException;
use App\Services\Payments\PaymentMatcher;
use App\Services\Payments\PaymentPackages;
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
use InvalidArgumentException;

class PaymentController extends Controller
{
    private const METHODS = [PaymentMethod::MobileMoney, PaymentMethod::Cash, PaymentMethod::Bank];

    private const PURPOSES = [PaymentPurpose::Renewal, PaymentPurpose::Installation, PaymentPurpose::Other];

    public function __construct(
        private readonly PaymentService $payments,
        private readonly GatewayRegistry $gateways,
        private readonly PaymentPackages $packages,
        private readonly PaymentMatcher $matcher,
        private readonly TenantContext $tenant,
    ) {}

    public function index(Request $request): View
    {
        $account = $this->tenant->account();
        $timezone = $this->timezone($account);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(PaymentStatus::class)],
            'method' => ['nullable', Rule::enum(PaymentMethod::class)],
            'purpose' => ['nullable', Rule::enum(PaymentPurpose::class)],
            'provider' => ['nullable', 'string', 'max:48'],
            'subscriber_id' => ['nullable', 'integer', $this->owned('subscribers', $account)],
            'from' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
        ]);

        $query = $this->filtered($filters, $timezone);
        $canViewRevenue = $request->user()->can(Permission::RevenueView->value);
        $currency = $this->currency($account);

        $totals = (clone $query)
            ->where('currency', $currency)
            ->selectRaw('status, COUNT(*) as aggregate_count, COALESCE(SUM(amount_minor), 0) as aggregate_sum')
            ->groupBy('status')
            ->toBase()
            ->get()
            ->keyBy('status');

        $count = fn (PaymentStatus $status) => (int) ($totals->get($status->value)?->aggregate_count ?? 0);
        $sum = fn (PaymentStatus $status) => new Money((int) ($totals->get($status->value)?->aggregate_sum ?? 0), $currency);

        $subscriber = filled($filters['subscriber_id'] ?? null)
            ? Subscriber::withTrashed()->find($filters['subscriber_id'])
            : null;

        return view('payments.index', [
            'payments' => $query->with(['subscriber', 'package'])->latest('id')->paginate((int) config('payments.per_page'))->withQueryString(),
            'filters' => $filters,
            'subscriber' => $subscriber,
            'statuses' => PaymentStatus::cases(),
            'methods' => PaymentMethod::cases(),
            'purposes' => PaymentPurpose::cases(),
            'providers' => ['manual', ...array_keys($this->gateways->registered())],
            'summary' => [
                'pending_count' => $count(PaymentStatus::Pending),
                'confirmed_count' => $count(PaymentStatus::Confirmed),
                'failed_count' => $count(PaymentStatus::Failed),
                'pending_total' => $canViewRevenue ? $sum(PaymentStatus::Pending) : null,
                'confirmed_total' => $canViewRevenue ? $sum(PaymentStatus::Confirmed) : null,
            ],
            'gateway' => $this->gateways->activeProvider(),
            'timezone' => $timezone,
            'refreshSeconds' => max(5, (int) config('payments.refresh_seconds')),
        ]);
    }

    public function create(Request $request): View
    {
        $account = $this->tenant->account();

        $data = $request->validate([
            'subscriber_id' => ['nullable', 'integer', $this->owned('subscribers', $account)->whereNull('deleted_at')],
        ]);

        $selected = filled($data['subscriber_id'] ?? null) ? Subscriber::query()->find($data['subscriber_id']) : null;

        $subscribers = Subscriber::query()
            ->orderBy('name')
            ->limit(500)
            ->get(['id', 'account_id', 'account_number', 'name', 'type', 'phone', 'package_id', 'mikrotik_device_id', 'discount_type', 'discount_value', 'discount_ends_at']);

        if ($selected !== null && ! $subscribers->contains('id', $selected->id)) {
            $subscribers->prepend($selected);
        }

        $packages = $this->packages->sellable((int) $account->id)->load('routers');

        return view('payments.create', [
            'selected' => $selected,
            'currency' => $this->currency($account),
            'methods' => self::METHODS,
            'purposes' => self::PURPOSES,
            'gateway' => $this->gateways->activeProvider(),
            'subscriberOptions' => $subscribers->map(fn (Subscriber $s) => [
                'number' => $s->account_number,
                'name' => $s->name,
                'type' => $s->type->value,
                'phone' => $s->phone,
                'packageId' => (string) $s->package_id,
                'router' => (string) $s->mikrotik_device_id,
                'prices' => $s->discount_value
                    ? $packages->filter(fn (Package $p) => $p->supports($s->type))
                        ->mapWithKeys(fn (Package $p) => [(string) $p->id => $this->packages->price($p, $s)->toDecimal()])
                        ->all()
                    : (object) [],
            ])->values()->all(),
            'packageOptions' => $packages->map(fn (Package $p) => [
                'id' => (string) $p->id,
                'label' => $p->name.' · '.$p->price()->format().' / '.$p->duration_value.' '.Str::plural($p->duration_unit->value, $p->duration_value)
                    .($p->status->value === 'hidden' ? ' (hidden)' : ''),
                'price' => $p->price()->toDecimal(),
                'types' => collect(SubscriberType::cases())->filter(fn ($t) => $p->supports($t))->map->value->values()->all(),
                'routers' => $p->routers->map(fn ($r) => (string) $r->id)->values()->all(),
            ])->values()->all(),
            'submissionToken' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $account = $this->tenant->account();

        $data = $request->validate([
            'method' => ['required', Rule::in(array_map(fn ($m) => $m->value, self::METHODS))],
            'purpose' => ['required', Rule::in(array_map(fn ($p) => $p->value, self::PURPOSES))],
            'subscriber_id' => ['nullable', 'integer', $this->owned('subscribers', $account)->whereNull('deleted_at')],
            'account_number' => ['nullable', 'string', 'max:32'],
            'package_id' => ['nullable', 'integer', $this->owned('packages', $account)->whereNull('deleted_at')],
            'amount' => ['required', 'string', 'max:24'],
            'payer_phone' => ['nullable', 'string', 'max:32'],
            'receipt_number' => ['nullable', 'string', 'max:64'],
            'renews_service' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:255'],
            'submission_token' => ['nullable', 'uuid'],
        ]);

        try {
            $amount = Money::fromDecimal(str_replace(',', '', $data['amount']), $this->currency($account));
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }

        $subscriber = null;
        $accountNumber = trim((string) ($data['account_number'] ?? ''));

        if (filled($data['subscriber_id'] ?? null)) {
            $subscriber = Subscriber::query()->findOrFail($data['subscriber_id']);
        } elseif ($accountNumber !== '') {
            $subscriber = $this->matcher->subscriber((int) $account->id, $accountNumber)
                ?? throw ValidationException::withMessages(['account_number' => 'No subscriber has this account number.']);
        }

        $method = PaymentMethod::from($data['method']);
        $purpose = PaymentPurpose::from($data['purpose']);
        $renews = $purpose === PaymentPurpose::Renewal && $request->boolean('renews_service');

        if ($renews && $subscriber === null) {
            throw ValidationException::withMessages(['account_number' => 'Enter the subscriber account number to renew service.']);
        }

        $package = $purpose === PaymentPurpose::Renewal && filled($data['package_id'] ?? null)
            ? Package::query()->findOrFail($data['package_id'])
            : null;

        $token = $data['submission_token'] ?? null;
        $metadata = array_filter([
            'note' => filled($data['note'] ?? null) ? trim($data['note']) : null,
            'payer_reference' => $subscriber?->account_number,
            'idempotency_key' => $token,
        ]);

        $paymentRequest = new PaymentRequest(
            amount: $amount,
            method: $method,
            purpose: $purpose,
            subscriber: $subscriber,
            package: $package,
            payerPhone: $data['payer_phone'] ?? null,
            channel: 'console',
            renewsService: $renews,
            receiptNumber: $method === PaymentMethod::MobileMoney ? null : ($data['receipt_number'] ?? null),
            metadata: $metadata,
        );

        try {
            if ($method === PaymentMethod::MobileMoney) {
                $payment = $this->once($account, $token, fn () => $this->payments->initiate($paymentRequest));
            } else {
                $payment = $this->payments->recordManual($paymentRequest);
            }
        } catch (PaymentException|GatewayException $e) {
            throw ValidationException::withMessages(['method' => $e->getMessage()]);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['method' => 'This payment is still being sent. Check the payment list before trying again.']);
        } catch (ValidationException $e) {
            $errors = $e->errors();

            if (isset($errors['subscriber_id'])) {
                $errors['account_number'] = $errors['subscriber_id'];
                unset($errors['subscriber_id']);
            }

            throw ValidationException::withMessages($errors);
        }

        $message = match ($payment->status) {
            PaymentStatus::Confirmed => 'Payment of '.$payment->amount()->format().' recorded.',
            PaymentStatus::Pending => 'Payment prompt sent. Waiting for the payer to approve it.',
            default => 'The payment could not be started: '.$payment->failure_reason,
        };

        return redirect()->route('payments.show', $payment)
            ->with(in_array($payment->status, [PaymentStatus::Confirmed, PaymentStatus::Pending], true) ? 'success' : 'error', $message);
    }

    public function show(Payment $payment): View
    {
        $payment->load(['subscriber', 'package', 'invoice', 'router', 'recorder']);

        return view('payments.show', [
            'payment' => $payment,
            'events' => $payment->events()->orderBy('id')->get(),
            'ledger' => $payment->ledgerEntries()->with('user')->orderBy('id')->get(),
            'timezone' => $this->timezone($this->tenant->account()),
            'refreshSeconds' => max(5, (int) config('payments.refresh_seconds')),
        ]);
    }

    public function refresh(Payment $payment): RedirectResponse
    {
        try {
            $payment = $this->payments->refresh($payment);
        } catch (PaymentException|GatewayException $e) {
            return redirect()->route('payments.show', $payment)->with('error', $e->getMessage());
        }

        $message = $payment->isPending()
            ? 'The payment is still pending.'
            : 'Payment is now '.$payment->status->value.'.';

        return redirect()->route('payments.show', $payment)->with('success', $message);
    }

    public function reverse(Request $request, Payment $payment): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [
            'reason.required' => 'Give a reason for the reversal.',
        ]);

        try {
            $this->payments->reverse($payment, $data['reason']);
        } catch (PaymentException $e) {
            return redirect()->route('payments.show', $payment)->with('error', $e->getMessage());
        }

        return redirect()->route('payments.show', $payment)->with('success', 'Payment reversed.');
    }

    private function once(Account $account, ?string $token, callable $create): Payment
    {
        if ($token === null) {
            return $create();
        }

        $key = 'payments:submission:'.$account->id.':'.$token;

        return Cache::lock($key.':lock', 60)->block(10, function () use ($key, $create) {
            $id = Cache::get($key);

            if ($id !== null && ($existing = Payment::query()->find($id))) {
                return $existing;
            }

            $payment = $create();
            Cache::put($key, $payment->id, now()->addDay());

            return $payment;
        });
    }

    private function filtered(array $filters, string $timezone): Builder
    {
        $query = Payment::query();

        foreach (['status', 'method', 'purpose', 'provider', 'subscriber_id'] as $field) {
            if (filled($filters[$field] ?? null)) {
                $query->where($field, $filters[$field]);
            }
        }

        if (filled($filters['from'] ?? null)) {
            $query->where('created_at', '>=', CarbonImmutable::createFromFormat('!Y-m-d', $filters['from'], $timezone)->utc());
        }

        if (filled($filters['to'] ?? null)) {
            $query->where('created_at', '<', CarbonImmutable::createFromFormat('!Y-m-d', $filters['to'], $timezone)->addDay()->utc());
        }

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($search)).'%';

            $query->where(function (Builder $query) use ($term, $search) {
                foreach (['receipt_number', 'provider_reference', 'payer_reference', 'payer_phone'] as $column) {
                    $query->orWhereRaw("LOWER({$column}) LIKE ? ESCAPE '!'", [$term]);
                }

                if (Str::isUuid($search)) {
                    $query->orWhere('reference', strtolower($search));
                }

                $digits = preg_replace('/\D/', '', $search);
                if (strlen($digits) >= 6 && preg_match('/^[\d\s\-+()]+$/', $search)) {
                    $query->orWhere('payer_phone', 'like', '%'.ltrim($digits, '0').'%');
                }

                $query->orWhereHas('subscriber', function (Builder $subscriber) use ($term) {
                    $subscriber->where(function (Builder $subscriber) use ($term) {
                        foreach (['name', 'account_number', 'username'] as $column) {
                            $subscriber->orWhereRaw("LOWER(subscribers.{$column}) LIKE ? ESCAPE '!'", [$term]);
                        }
                    });
                });
            });
        }

        return $query;
    }

    private function owned(string $table, Account $account): mixed
    {
        return Rule::exists($table, 'id')->where('account_id', $account->id);
    }

    private function currency(Account $account): string
    {
        return strtoupper($account->currency ?: config('billing.defaults.currency'));
    }

    private function timezone(Account $account): string
    {
        return $account->timezone ?: config('billing.defaults.timezone');
    }
}
