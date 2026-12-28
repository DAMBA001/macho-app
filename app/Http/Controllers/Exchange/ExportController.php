<?php

namespace App\Http\Controllers\Exchange;

use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Enums\SubscriberType;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Services\Exchange\CsvExport;
use App\Services\Exchange\ExportDefinition;
use App\Services\Exchange\Exports;
use App\Services\Exchange\RecordFilters;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportController extends Controller
{
    private const DATE = ['nullable', 'bail', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'];

    private const SEARCH = ['nullable', 'bail', 'string', 'max:100', 'not_regex:/\x00/'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Exports $exports,
        private readonly CsvExport $csv,
    ) {}

    public function index(Request $request): View
    {
        $account = $this->account();
        $user = $request->user();

        $allowed = [
            'subscribers' => $user->can(Permission::SubscribersExport->value),
            'payments' => $user->can(Permission::PaymentsExport->value),
            'sessions' => $user->can(Permission::SessionsView->value) && $user->can(Permission::ReportsView->value),
        ];

        $failed = $request->session()->get('exchange.export');
        $old = $request->old();

        $subscribers = collect();

        if ($allowed['payments'] || $allowed['sessions']) {
            $columns = ['id', 'account_number', 'name'];
            $subscribers = Subscriber::query()->orderBy('name')->orderBy('id')
                ->limit(max(1, (int) config('exchange.exports.subscriber_options', 500)))
                ->get($columns);

            $chosen = $old['subscriber_id'] ?? null;

            if (is_scalar($chosen) && preg_match('/^\d{1,18}$/', (string) $chosen) && ! $subscribers->contains('id', (int) $chosen)) {
                $extra = Subscriber::withTrashed()->find((int) $chosen, $columns);
                if ($extra !== null) {
                    $subscribers->prepend($extra);
                }
            }
        }

        return view('exchange.exports', [
            'allowed' => $allowed,
            'failed' => is_string($failed) ? $failed : null,
            'old' => array_filter($old, fn ($value) => is_scalar($value)),
            'maxRows' => $this->csv->maxRows(),
            'timezone' => RecordFilters::timezone($account),
            'types' => SubscriberType::cases(),
            'subscriberStatuses' => SubscriberStatus::cases(),
            'paymentStatuses' => PaymentStatus::cases(),
            'methods' => PaymentMethod::cases(),
            'purposes' => PaymentPurpose::cases(),
            'providers' => $allowed['payments'] ? $this->providers() : [],
            'packages' => $allowed['subscribers'] ? Package::withTrashed()->orderBy('name')->get(['id', 'name', 'deleted_at']) : collect(),
            'routers' => $allowed['subscribers'] || $allowed['sessions'] ? MikrotikDevice::query()->orderBy('name')->get(['id', 'name']) : collect(),
            'subscribers' => $subscribers,
            'sessionRange' => $this->exports->sessionRange($account),
            'maxSessionDays' => $this->exports->maxSessionDays(),
        ]);
    }

    /**
     * Page shown after password confirmation. It starts the download and
     * keeps the user in the console.
     */
    public function ready(Request $request): View
    {
        $this->account();

        $export = explode('.', (string) $request->route()->getName())[1];

        $query = $request->getQueryString();
        $back = match (true) {
            $request->user()->can(Permission::ReportsView->value) => route('exports.index').'#export-'.$export,
            $export === 'subscribers' => route('subscribers.index'),
            $export === 'payments' => route('payments.index'),
            default => route('sessions.index'),
        };

        return view('exchange.ready', [
            'export' => $export,
            'download' => route("exports.{$export}").($query ? '?'.$query : ''),
            'back' => $back,
        ]);
    }

    public function subscribers(Request $request): StreamedResponse|RedirectResponse
    {
        $account = $this->account();

        return $this->export($request, 'subscribers', [
            'q' => self::SEARCH,
            'type' => ['nullable', Rule::enum(SubscriberType::class)],
            'status' => ['nullable', Rule::enum(SubscriberStatus::class)],
            'package_id' => $this->owned('packages', $account),
            'mikrotik_device_id' => $this->owned('mikrotik_devices', $account),
        ], fn (array $filters) => $this->exports->subscribers($filters));
    }

    public function payments(Request $request): StreamedResponse|RedirectResponse
    {
        $account = $this->account();

        return $this->export($request, 'payments', [
            'q' => self::SEARCH,
            'status' => ['nullable', Rule::enum(PaymentStatus::class)],
            'method' => ['nullable', Rule::enum(PaymentMethod::class)],
            'purpose' => ['nullable', Rule::enum(PaymentPurpose::class)],
            'provider' => ['nullable', 'bail', 'string', 'max:48', 'not_regex:/\x00/'],
            'subscriber_id' => $this->owned('subscribers', $account),
            'from' => self::DATE,
            'to' => self::DATE,
        ], fn (array $filters) => $this->exports->payments($filters));
    }

    public function sessions(Request $request): StreamedResponse|RedirectResponse
    {
        $account = $this->account();

        return $this->export($request, 'sessions', [
            'q' => self::SEARCH,
            'type' => ['nullable', Rule::enum(SubscriberType::class)],
            'mikrotik_device_id' => $this->owned('mikrotik_devices', $account),
            'subscriber_id' => $this->owned('subscribers', $account),
            'from' => self::DATE,
            'to' => self::DATE,
        ], function (array $filters) use ($account) {
            $range = $this->exports->sessionRange($account, $filters['from'] ?? null, $filters['to'] ?? null);
            $timezone = RecordFilters::timezone($account);
            $from = RecordFilters::day($range['from'], $timezone);
            $to = RecordFilters::day($range['to'], $timezone);

            if ($from->greaterThan($to)) {
                throw ValidationException::withMessages(['to' => 'The end date must be on or after the start date.']);
            }

            $max = $this->exports->maxSessionDays();

            if ($from->addDays($max)->lessThanOrEqualTo($to)) {
                throw ValidationException::withMessages(['to' => "Choose a date range of {$max} days or fewer."]);
            }

            return $this->exports->sessions($range + $filters);
        });
    }

    /** @param  callable(array): ExportDefinition  $build */
    private function export(Request $request, string $name, array $rules, callable $build): StreamedResponse|RedirectResponse
    {
        try {
            $filters = Validator::make($request->query(), $rules, [
                'not_regex' => 'The :attribute contains characters that cannot be used.',
            ], [
                'q' => 'search',
                'package_id' => 'package',
                'mikrotik_device_id' => 'router',
                'subscriber_id' => 'subscriber',
                'provider' => 'source',
            ])->validate();

            $filters = array_filter($filters, fn ($value) => filled($value));
            $export = $build($filters);
            $rows = $this->csv->count($export);
            $max = $this->csv->maxRows();

            if ($rows > $max) {
                throw ValidationException::withMessages([
                    'export' => 'More than '.number_format($max).' rows match. Narrow the filters and try again.',
                ]);
            }
        } catch (ValidationException $exception) {
            if ($request->expectsJson() || ! $request->user()->can(Permission::ReportsView->value)) {
                throw $exception;
            }

            return redirect()->to(route('exports.index').'#export-'.$name)
                ->withErrors($exception->errors(), $name)
                ->withInput(array_filter($request->only(array_keys($rules)), fn ($value) => is_scalar($value)))
                ->with('exchange.export', $name);
        }

        return $this->csv->download($export, $rows);
    }

    private function account(): Account
    {
        abort_if($this->tenant->id() === null, 403);

        return $this->tenant->account();
    }

    private function owned(string $table, Account $account): array
    {
        return ['nullable', 'bail', 'integer', 'digits_between:1,18', Rule::exists($table, 'id')->where('account_id', $account->id)];
    }

    /** @return list<string> */
    private function providers(): array
    {
        $used = Payment::query()->distinct()->orderBy('provider')->limit(50)->pluck('provider')->all();

        return array_values(array_unique(['manual', ...array_keys((array) config('billing.payment_gateways', [])), ...$used]));
    }
}
