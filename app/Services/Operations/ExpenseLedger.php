<?php

namespace App\Services\Operations;

use App\Contracts\AuditLogger;
use App\Models\Account;
use App\Models\Expense;
use App\Models\Site;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class ExpenseLedger
{
    public const FIELDS = ['site_id', 'category', 'description', 'amount_minor', 'currency', 'method', 'reference', 'incurred_at'];

    public const PERIODS = ['day' => 'Day', 'week' => 'Week', 'month' => 'Month', 'year' => 'Year'];

    private const NO_RECEIPT = ['receipt_path' => null, 'receipt_name' => null, 'receipt_mime' => null, 'receipt_size' => null];

    public function __construct(
        private readonly OperationsWorkspace $workspace,
        private readonly ExpenseReceipts $receipts,
        private readonly AuditLogger $audit,
    ) {}

    /** @param  array<string, mixed>  $attributes */
    public function create(array $attributes, ?User $recorder = null, ?UploadedFile $receipt = null): Expense
    {
        $account = $this->workspace->account();
        $values = $this->clean($attributes, $this->workspace->currency($account));
        $stored = $receipt ? $this->receipts->store($receipt, (int) $account->id) : [];

        try {
            return DB::transaction(function () use ($account, $values, $stored, $recorder) {
                $expense = new Expense($values + $stored);
                $expense->account_id = $account->id;
                $expense->recorded_by = $recorder && (int) $recorder->account_id === (int) $account->id ? $recorder->id : null;
                $expense->save();

                $this->audit->record('expense.created', $expense, new: $this->snapshot($expense));

                return $expense;
            });
        } catch (Throwable $e) {
            $this->receipts->delete($stored['receipt_path'] ?? null, (int) $account->id);

            throw $e;
        }
    }

    /** @param  array<string, mixed>  $attributes */
    public function update(Expense $expense, array $attributes, ?UploadedFile $receipt = null, bool $removeReceipt = false): Expense
    {
        $account = $this->workspace->account();
        $values = $this->clean($attributes, $expense->currency);
        $stored = $receipt ? $this->receipts->store($receipt, (int) $account->id) : null;
        $replaced = null;

        try {
            $updated = DB::transaction(function () use ($expense, $values, $stored, $removeReceipt, &$replaced) {
                $expense = Expense::query()->lockForUpdate()->findOrFail($expense->getKey());
                $before = $this->snapshot($expense);
                $previousPath = $expense->receipt_path;

                $expense->fill($values);

                if ($stored !== null) {
                    $expense->fill($stored);
                } elseif ($removeReceipt) {
                    $expense->fill(self::NO_RECEIPT);
                }

                $expense->save();
                $replaced = $previousPath !== $expense->receipt_path ? $previousPath : null;

                $after = $this->snapshot($expense);
                $changed = array_filter(array_keys($after), fn (string $key) => $before[$key] !== $after[$key]);

                if ($changed !== [] || $replaced !== null) {
                    $keys = array_flip($changed);
                    $this->audit->record('expense.updated', $expense, array_intersect_key($before, $keys), array_intersect_key($after, $keys),
                        $stored !== null ? ['receipt' => $previousPath ? 'replaced' : 'added'] : ($replaced !== null ? ['receipt' => 'removed'] : []));
                }

                return $expense;
            });
        } catch (Throwable $e) {
            $this->receipts->delete($stored['receipt_path'] ?? null, (int) $account->id);

            throw $e;
        }

        $this->receipts->delete($replaced, (int) $account->id);

        return $updated;
    }

    public function delete(Expense $expense): void
    {
        $account = $this->workspace->account();

        $path = DB::transaction(function () use ($expense) {
            $expense = Expense::query()->lockForUpdate()->findOrFail($expense->getKey());
            $this->audit->record('expense.deleted', $expense, old: $this->snapshot($expense));
            $expense->delete();

            return $expense->receipt_path;
        });

        $this->receipts->delete($path, (int) $account->id);
    }

    /** @param  array<string, mixed>  $filters */
    public function filtered(array $filters, string $timezone): Builder
    {
        $query = Expense::query();

        foreach (['category', 'method', 'site_id'] as $column) {
            if (filled($filters[$column] ?? null)) {
                $query->where($column, $filters[$column]);
            }
        }

        if (($filters['receipt'] ?? null) === 'with') {
            $query->whereNotNull('receipt_path');
        } elseif (($filters['receipt'] ?? null) === 'without') {
            $query->whereNull('receipt_path');
        }

        if (filled($filters['from'] ?? null)) {
            $query->where('incurred_at', '>=', $this->workspace->startOfDay($filters['from'], $timezone));
        }

        if (filled($filters['to'] ?? null)) {
            $next = CarbonImmutable::createFromFormat('!Y-m-d', $filters['to'])->addDay()->toDateString();
            $query->where('incurred_at', '<', $this->workspace->startOfDay($next, $timezone));
        }

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $term = OperationsWorkspace::search($search);
            $query->where(fn (Builder $query) => $query
                ->whereRaw("LOWER(expenses.description) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(expenses.reference) LIKE ? ESCAPE '!'", [$term]));
        }

        return $query;
    }

    /**
     * Totals of the matching expenses, overall, by category and by period.
     *
     * @return array{count: int, totals: list<Money>, categories: list<array{category: string, count: int, total: Money}>, periods: list<array{label: string, from: string, to: string, count: int, total: Money}>}
     */
    public function totals(Builder $query, Account $account, string $period = 'month'): array
    {
        $timezone = $this->workspace->timezone($account);
        $currency = $this->workspace->currency($account);
        $totals = [];
        $categories = [];
        $periods = [];
        $count = 0;

        $rows = (clone $query)->reorder()->toBase()
            ->select(['category', 'amount_minor', 'currency', 'incurred_at'])
            ->cursor();

        foreach ($rows as $row) {
            $code = strtoupper(trim($row->currency));
            $amount = (int) $row->amount_minor;
            $count++;

            $totals[$code] = ($totals[$code] ?? 0) + $amount;

            $key = $row->category.'|'.$code;
            $categories[$key] ??= ['category' => $row->category, 'currency' => $code, 'count' => 0, 'minor' => 0];
            $categories[$key]['count']++;
            $categories[$key]['minor'] += $amount;

            [$start, $end, $label] = $this->bucket(CarbonImmutable::parse($row->incurred_at, 'UTC')->setTimezone($timezone), $period);
            $key = $start->toDateString().'|'.$code;
            $periods[$key] ??= ['label' => $label, 'from' => $start->toDateString(), 'to' => $end->toDateString(), 'currency' => $code, 'count' => 0, 'minor' => 0];
            $periods[$key]['count']++;
            $periods[$key]['minor'] += $amount;
        }

        usort($categories, fn (array $a, array $b) => [$b['minor'], $a['category']] <=> [$a['minor'], $b['category']]);
        krsort($periods);

        $money = fn (array $row) => [
            ...array_diff_key($row, ['minor' => 0, 'currency' => 0]),
            'total' => new Money($row['minor'], $row['currency']),
        ];

        return [
            'count' => $count,
            'totals' => $totals === [] ? [Money::zero($currency)] : array_map(fn (string $code, int $minor) => new Money($minor, $code), array_keys($totals), $totals),
            'categories' => array_map($money, $categories),
            'periods' => array_values(array_map($money, $periods)),
        ];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string} */
    private function bucket(CarbonImmutable $at, string $period): array
    {
        return match ($period) {
            'day' => [$at->startOfDay(), $at->startOfDay(), $at->format('j M Y')],
            'week' => [$at->startOfWeek(CarbonImmutable::MONDAY), $at->endOfWeek(CarbonImmutable::SUNDAY), 'Week of '.$at->startOfWeek(CarbonImmutable::MONDAY)->format('j M Y')],
            'year' => [$at->startOfYear(), $at->endOfYear(), $at->format('Y')],
            default => [$at->startOfMonth(), $at->endOfMonth(), $at->format('F Y')],
        };
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function clean(array $attributes, string $currency): array
    {
        $values = array_intersect_key($attributes, array_flip(self::FIELDS));
        $values['currency'] = $currency;

        if (filled($values['site_id'] ?? null) && ! Site::query()->whereKey($values['site_id'])->exists()) {
            throw ValidationException::withMessages(['site_id' => 'Choose one of your sites.']);
        }

        if (array_key_exists('amount_minor', $values) && (int) $values['amount_minor'] <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount greater than zero.']);
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private function snapshot(Expense $expense): array
    {
        return OperationsWorkspace::snapshot($expense, [...self::FIELDS, 'receipt_name']);
    }
}
