<?php

namespace App\Services\Reporting;

use App\Enums\LedgerEntryType;
use App\Enums\PaymentMethod;
use App\Enums\SubscriberStatus;
use App\Models\Account;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\MikrotikDevice;
use App\Models\NetworkSession;
use App\Models\Package;
use App\Models\Site;
use App\Models\Subscriber;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Aggregated reporting queries for the active account. */
class ReportQueries
{
    public function __construct(private readonly ReportingWorkspace $workspace) {}

    /** @return array{today: int, month: int} */
    public function revenueToDate(): array
    {
        $account = $this->workspace->account();
        $now = ReportingWorkspace::now($account);
        $today = $now->startOfDay();
        $month = $now->startOfMonth();

        $row = $this->ledger($account, $month, $month->addMonthNoOverflow()->startOfDay())
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN ledger_entries.occurred_at >= ? AND ledger_entries.occurred_at < ? THEN ledger_entries.amount_minor ELSE 0 END), 0) AS today, COALESCE(SUM(ledger_entries.amount_minor), 0) AS month',
                [ReportingWorkspace::utc($today), ReportingWorkspace::utc($today->addDay()->startOfDay())],
            )
            ->first();

        return ['today' => (int) $row->today, 'month' => (int) $row->month];
    }

    /** @return array{active: int, expiring: int} */
    public function subscriberCounts(): array
    {
        $account = $this->workspace->account();
        $now = CarbonImmutable::now('UTC');
        $at = ReportingWorkspace::utc($now);
        $until = ReportingWorkspace::utc($now->addDays((int) config('reporting.dashboard.expiring_days', 7)));

        $row = Subscriber::query()
            ->where('account_id', $account->id)
            ->where('status', SubscriberStatus::Active->value)
            ->toBase()
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN expires_at IS NULL OR expires_at > ? OR grace_until > ? THEN 1 ELSE 0 END), 0) AS active, COALESCE(SUM(CASE WHEN expires_at > ? AND expires_at <= ? THEN 1 ELSE 0 END), 0) AS expiring',
                [$at, $at, $at, $until],
            )
            ->first();

        return ['active' => (int) $row->active, 'expiring' => (int) $row->expiring];
    }

    public function onlineSubscribers(): int
    {
        $account = $this->workspace->account();

        return NetworkSession::query()
            ->where('account_id', $account->id)
            ->online()
            ->whereNotNull('subscriber_id')
            ->distinct()
            ->count('subscriber_id');
    }

    /** @return array{revenue: Money, payments: int, reversals: int, reversed: Money} */
    public function revenueSummary(ReportPeriod $period): array
    {
        $account = $this->workspace->account();

        $row = $this->ledger($account, $period->start(), $period->end())
            ->selectRaw(
                'COALESCE(SUM(amount_minor), 0) AS revenue, COALESCE(SUM(CASE WHEN type = ? THEN 1 ELSE 0 END), 0) AS payments, COALESCE(SUM(CASE WHEN type = ? THEN 1 ELSE 0 END), 0) AS reversals, COALESCE(SUM(CASE WHEN type = ? THEN amount_minor ELSE 0 END), 0) AS reversed',
                [LedgerEntryType::Payment->value, LedgerEntryType::Reversal->value, LedgerEntryType::Reversal->value],
            )
            ->first();

        return [
            'revenue' => ReportingWorkspace::money((int) $row->revenue, $account),
            'payments' => (int) $row->payments,
            'reversals' => (int) $row->reversals,
            'reversed' => ReportingWorkspace::money((int) $row->reversed, $account),
        ];
    }

    /** @return list<array{label: string, value: int}> */
    public function revenueSeries(ReportPeriod $period): array
    {
        $account = $this->workspace->account();

        return $this->series($this->ledger($account, $period->start(), $period->end()), 'ledger_entries.occurred_at', 'ledger_entries.amount_minor', $period);
    }

    /** @return list<array{label: string, value: int}> */
    public function newSubscriberSeries(ReportPeriod $period): array
    {
        return $this->series($this->newSubscribers($this->workspace->account(), $period), 'subscribers.created_at', '1', $period);
    }

    public function newSubscriberCount(ReportPeriod $period): int
    {
        return $this->newSubscribers($this->workspace->account(), $period)->count();
    }

    /** @return list<array{id: int, name: string, archived: bool, payments: int, total: Money}> */
    public function topPackages(ReportPeriod $period, ?int $limit = null): array
    {
        $account = $this->workspace->account();
        $limit ??= (int) config('reporting.analytics.top_packages', 10);

        $entries = $this->paidEntries($account, $period)
            ->leftJoin('invoices', fn (JoinClause $join) => $join
                ->on('invoices.id', '=', 'payments.invoice_id')
                ->on('invoices.account_id', '=', 'payments.account_id'));

        $rows = $this->grouped($entries, 'COALESCE(payments.package_id, invoices.package_id)')
            ->whereNotNull('group_key')
            ->limit($limit)
            ->get();

        $packages = Package::withTrashed()
            ->where('account_id', $account->id)
            ->whereIn('id', $rows->pluck('group_key')->all())
            ->get(['id', 'name', 'deleted_at'])
            ->keyBy('id');

        return $rows->filter(fn ($row) => $packages->has((int) $row->group_key))
            ->map(function ($row) use ($packages, $account) {
                $package = $packages->get((int) $row->group_key);

                return [
                    'id' => (int) $package->id,
                    'name' => (string) $package->name,
                    'archived' => $package->trashed(),
                    'payments' => (int) $row->payments,
                    'total' => ReportingWorkspace::money((int) $row->total, $account),
                ];
            })
            ->values()
            ->all();
    }

    /** @return list<array{method: string, label: string, payments: int, total: Money}> */
    public function paymentMethods(ReportPeriod $period): array
    {
        $account = $this->workspace->account();

        return $this->grouped($this->paidEntries($account, $period), 'payments.method')
            ->get()
            ->map(fn ($row) => [
                'method' => (string) $row->group_key,
                'label' => self::methodLabel((string) $row->group_key),
                'payments' => (int) $row->payments,
                'total' => ReportingWorkspace::money((int) $row->total, $account),
            ])
            ->all();
    }

    /** @return list<array{id: int|null, name: string, payments: int, total: Money}> */
    public function routers(ReportPeriod $period): array
    {
        $account = $this->workspace->account();
        $rows = $this->grouped($this->paidEntries($account, $period), 'payments.mikrotik_device_id')->get();

        $names = MikrotikDevice::query()
            ->where('account_id', $account->id)
            ->whereIn('id', $rows->pluck('group_key')->filter()->all())
            ->pluck('name', 'id');

        return $rows->map(function ($row) use ($names, $account) {
            $id = $row->group_key === null ? null : (int) $row->group_key;

            return [
                'id' => $id,
                'name' => $id === null ? 'No router' : (string) ($names[$id] ?? 'Router #'.$id),
                'payments' => (int) $row->payments,
                'total' => ReportingWorkspace::money((int) $row->total, $account),
            ];
        })->all();
    }

    /**
     * @return array{rows: list<array{id: int|null, name: string, revenue: Money, expenses: Money, profit: Money}>, revenue: Money, expenses: Money, profit: Money}
     */
    public function profitAndLoss(ReportPeriod $period): array
    {
        $account = $this->workspace->account();

        $entries = $this->ledger($account, $period->start(), $period->end())
            ->leftJoin('payments', fn (JoinClause $join) => $join
                ->on('payments.id', '=', 'ledger_entries.payment_id')
                ->on('payments.account_id', '=', 'ledger_entries.account_id'))
            ->leftJoin('subscribers', fn (JoinClause $join) => $join
                ->on('subscribers.id', '=', DB::raw('COALESCE(ledger_entries.subscriber_id, payments.subscriber_id)'))
                ->on('subscribers.account_id', '=', 'ledger_entries.account_id'))
            ->leftJoin('mikrotik_devices', fn (JoinClause $join) => $join
                ->on('mikrotik_devices.id', '=', 'payments.mikrotik_device_id')
                ->on('mikrotik_devices.account_id', '=', 'ledger_entries.account_id'));

        $revenue = [];
        foreach ($this->grouped($entries, 'COALESCE(subscribers.site_id, mikrotik_devices.site_id)')->get() as $row) {
            $revenue[$row->group_key === null ? 0 : (int) $row->group_key] = (int) $row->total;
        }

        $expenses = [];
        $spent = Expense::query()
            ->where('account_id', $account->id)
            ->where('currency', ReportingWorkspace::currency($account))
            ->where('incurred_at', '>=', ReportingWorkspace::utc($period->start()))
            ->where('incurred_at', '<', ReportingWorkspace::utc($period->end()))
            ->toBase()
            ->selectRaw('site_id, SUM(amount_minor) AS total')
            ->groupBy('site_id')
            ->get();

        foreach ($spent as $row) {
            $expenses[$row->site_id === null ? 0 : (int) $row->site_id] = (int) $row->total;
        }

        $sites = Site::query()->where('account_id', $account->id)->orderBy('name')->pluck('name', 'id');
        $money = fn (int $minor) => ReportingWorkspace::money($minor, $account);
        $rows = [];

        foreach ($sites as $id => $name) {
            if (! isset($revenue[$id]) && ! isset($expenses[$id])) {
                continue;
            }

            $in = $revenue[$id] ?? 0;
            $out = $expenses[$id] ?? 0;
            unset($revenue[$id], $expenses[$id]);
            $rows[] = ['id' => (int) $id, 'name' => (string) $name, 'revenue' => $money($in), 'expenses' => $money($out), 'profit' => $money($in - $out)];
        }

        usort($rows, fn (array $a, array $b) => [$b['profit']->minor, $a['name']] <=> [$a['profit']->minor, $b['name']]);

        if ($revenue !== [] || $expenses !== []) {
            $in = array_sum($revenue);
            $out = array_sum($expenses);
            $rows[] = ['id' => null, 'name' => 'Unassigned', 'revenue' => $money($in), 'expenses' => $money($out), 'profit' => $money($in - $out)];
        }

        $in = array_sum(array_map(fn (array $row) => $row['revenue']->minor, $rows));
        $out = array_sum(array_map(fn (array $row) => $row['expenses']->minor, $rows));

        return ['rows' => $rows, 'revenue' => $money($in), 'expenses' => $money($out), 'profit' => $money($in - $out)];
    }

    public static function methodLabel(string $method): string
    {
        return match (PaymentMethod::tryFrom($method)) {
            PaymentMethod::MobileMoney => 'Mobile money',
            PaymentMethod::Bank => 'Bank transfer',
            default => Str::ucfirst(str_replace('_', ' ', $method)),
        };
    }

    private function ledger(Account $account, CarbonInterface $from, CarbonInterface $until): Builder
    {
        return LedgerEntry::query()
            ->where('ledger_entries.account_id', $account->id)
            ->where('ledger_entries.currency', ReportingWorkspace::currency($account))
            ->where('ledger_entries.occurred_at', '>=', ReportingWorkspace::utc($from))
            ->where('ledger_entries.occurred_at', '<', ReportingWorkspace::utc($until))
            ->toBase();
    }

    private function paidEntries(Account $account, ReportPeriod $period): Builder
    {
        return $this->ledger($account, $period->start(), $period->end())
            ->join('payments', fn (JoinClause $join) => $join
                ->on('payments.id', '=', 'ledger_entries.payment_id')
                ->on('payments.account_id', '=', 'ledger_entries.account_id'));
    }

    private function grouped(Builder $entries, string $key): Builder
    {
        $inner = $entries->selectRaw(
            "{$key} AS group_key, ledger_entries.amount_minor AS amount, CASE WHEN ledger_entries.type = ? THEN 1 ELSE 0 END AS paid",
            [LedgerEntryType::Payment->value],
        );

        return DB::query()->fromSub($inner, 'entries')
            ->selectRaw('group_key, SUM(amount) AS total, SUM(paid) AS payments')
            ->groupBy('group_key')
            ->orderByDesc('total')
            ->orderBy('group_key');
    }

    private function newSubscribers(Account $account, ReportPeriod $period): Builder
    {
        return Subscriber::withTrashed()
            ->where('subscribers.account_id', $account->id)
            ->where('subscribers.created_at', '>=', ReportingWorkspace::utc($period->start()))
            ->where('subscribers.created_at', '<', ReportingWorkspace::utc($period->end()))
            ->toBase();
    }

    /** @return list<array{label: string, value: int}> */
    private function series(Builder $query, string $column, string $value, ReportPeriod $period): array
    {
        $buckets = $period->buckets();
        $columns = [];
        $bindings = [];

        foreach ($buckets as $index => $bucket) {
            $columns[] = "COALESCE(SUM(CASE WHEN {$column} >= ? AND {$column} < ? THEN {$value} ELSE 0 END), 0) AS b{$index}";
            $bindings[] = ReportingWorkspace::utc($bucket['start']);
            $bindings[] = ReportingWorkspace::utc($bucket['end']);
        }

        $row = $query->selectRaw(implode(', ', $columns), $bindings)->first();

        return array_map(fn (array $bucket, int $index) => [
            'label' => $bucket['label'],
            'value' => (int) $row->{'b'.$index},
        ], $buckets, array_keys($buckets));
    }
}
