<?php

namespace App\Http\Controllers\Reporting;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Services\Reporting\DailySalesReport;
use App\Services\Reporting\DashboardFigures;
use App\Services\Reporting\ReportingWorkspace;
use App\Services\Reporting\ReportPeriod;
use App\Services\Reporting\ReportQueries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AnalyticsController extends Controller
{
    public function __construct(
        private readonly ReportingWorkspace $workspace,
        private readonly ReportQueries $queries,
    ) {}

    public function index(Request $request, DailySalesReport $dailySales): View
    {
        $account = $this->account($request);
        $user = $request->user();
        $rangeError = null;

        try {
            $period = $this->period($request, $account);
        } catch (ValidationException $exception) {
            $rangeError = collect($exception->errors())->flatten()->first();
            $period = $this->defaultPeriod($account);
        }

        $revenue = $user->can(Permission::RevenueView->value);
        $subscribers = $user->can(Permission::SubscribersView->value);
        $expenses = $revenue && $user->can(Permission::ExpensesView->value);

        $subscriberSeries = $subscribers ? $this->queries->newSubscriberSeries($period) : null;

        return view('reporting.analytics', [
            'period' => $period,
            'rangeError' => $rangeError,
            'currency' => ReportingWorkspace::currency($account),
            'today' => ReportingWorkspace::now($account)->startOfDay(),
            'summary' => $revenue ? $this->queries->revenueSummary($period) : null,
            'revenueSeries' => $revenue ? $this->queries->revenueSeries($period) : null,
            'subscriberSeries' => $subscriberSeries,
            'newSubscribers' => $subscriberSeries === null ? null : array_sum(array_column($subscriberSeries, 'value')),
            'packages' => $revenue ? $this->queries->topPackages($period) : null,
            'methods' => $revenue ? $this->queries->paymentMethods($period) : null,
            'routers' => $revenue ? $this->queries->routers($period) : null,
            'profitAndLoss' => $expenses ? $this->queries->profitAndLoss($period) : null,
            'dailySales' => $revenue ? [
                'staff' => $dailySales->eligibleStaff($account),
                'recipients' => $dailySales->recipientIds($account),
                'hour' => $dailySales->hour($account),
                'lastSent' => $account->setting('reporting.daily_sales_sent_for'),
                'enabled' => (bool) config('reporting.daily_sales.enabled', true),
            ] : null,
        ]);
    }

    public function dashboard(Request $request, DashboardFigures $figures): JsonResponse
    {
        $account = $this->account($request);

        $data = array_map(
            fn (array $figure) => ['value' => $figure['value'], 'formatted' => $figure['formatted'], 'hint' => $figure['hint']],
            $figures->for($request->user()),
        );

        return response()->json([
            'figures' => (object) $data,
            'updated_at' => ReportingWorkspace::now($account)->format('H:i:s'),
        ])->header('Cache-Control', 'no-store');
    }

    public function updateDailySales(Request $request, DailySalesReport $dailySales): RedirectResponse
    {
        $account = $this->account($request);

        $data = $request->validate([
            'recipient_ids' => ['nullable', 'array', 'max:'.(int) config('reporting.daily_sales.max_recipients', 50)],
            'recipient_ids.*' => ['integer', 'distinct', Rule::exists('users', 'id')
                ->where('account_id', $account->id)
                ->where('is_active', true)
                ->whereIn('role', DailySalesReport::eligibleRoles())],
            'hour' => ['required', 'integer', 'between:0,23'],
        ], [
            'recipient_ids.*.exists' => 'Choose active staff members of this workspace who can view revenue.',
        ]);

        $ids = array_map('intval', $data['recipient_ids'] ?? []);
        $dailySales->update($ids, (int) $data['hour']);

        $range = array_filter($request->only(['from', 'to']), fn ($value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value));

        return redirect()->route('analytics.index', $range)->with('success', $ids === []
            ? 'The daily sales email is off.'
            : 'Daily sales email settings saved.');
    }

    private function account(Request $request): Account
    {
        abort_if($request->user()?->account_id === null, 403);

        return $this->workspace->account();
    }

    private function defaultPeriod(Account $account): ReportPeriod
    {
        $today = ReportingWorkspace::now($account)->toDateString();

        return new ReportPeriod($this->defaultStart($today), $today, ReportingWorkspace::timezone($account));
    }

    private function defaultStart(string $to): string
    {
        $days = min((int) config('reporting.analytics.max_days', 366), (int) config('reporting.analytics.default_days', 30));

        return ReportPeriod::day($to, 'UTC')->subDays($days - 1)->toDateString();
    }

    private function period(Request $request, Account $account): ReportPeriod
    {
        $rules = ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'];
        $data = $request->validate(['from' => $rules, 'to' => $rules]);

        $timezone = ReportingWorkspace::timezone($account);
        $max = (int) config('reporting.analytics.max_days', 366);
        $today = ReportingWorkspace::now($account)->toDateString();

        $from = $data['from'] ?? null;
        $to = $data['to'] ?? null;

        if ($from !== null && $to === null) {
            $to = max($from, $today);
        }

        $to ??= $today;
        $from ??= $this->defaultStart($to);

        if ($from > $to) {
            throw ValidationException::withMessages(['to' => 'The end date must be on or after the start date.']);
        }

        $period = new ReportPeriod($from, $to, $timezone);

        if ($period->days() > $max) {
            throw ValidationException::withMessages(['from' => "Choose a range of at most {$max} days."]);
        }

        return $period;
    }
}
