<?php

namespace App\Services\Subscribers;

use App\Contracts\AuditLogger;
use App\Enums\PaymentStatus;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Services\Invoicing\BillingDocuments;
use App\Support\Money;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Builds a subscriber's account statement for a period of whole days. */
class SubscriberStatement
{
    public function __construct(
        private readonly BillingDocuments $documents,
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{from: string, to: string} */
    public function defaultPeriod(Account $account): array
    {
        $today = CarbonImmutable::now($this->timezone($account));
        $days = max(1, min((int) config('subscribers.statement.default_days', 90), $this->maxDays()));

        return ['from' => $today->subDays($days - 1)->toDateString(), 'to' => $today->toDateString()];
    }

    public function pdf(Subscriber $subscriber, string $from, string $to, bool $withTotals): Response
    {
        $account = $this->tenant->account();
        $data = $this->build($subscriber, $from, $to, $withTotals);
        $data['brand'] = ['logo' => $this->documents->logoData($account)] + $this->documents->brand($account);

        $pdf = $this->documents->render(view('subscribers.pdf.statement', $data)->render());

        $this->audit->record('subscriber.statement_downloaded', $subscriber, context: ['from' => $from, 'to' => $to]);

        $filename = (Str::slug("statement-{$subscriber->account_number}-{$from}-{$to}") ?: 'statement').'.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string, mixed> */
    public function build(Subscriber $subscriber, string $from, string $to, bool $withTotals): array
    {
        $account = $this->tenant->account();

        if ((int) $subscriber->account_id !== (int) $account->id) {
            throw (new ModelNotFoundException)->setModel(Subscriber::class, [$subscriber->getKey()]);
        }

        $timezone = $this->timezone($account);
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $from, $timezone);
        $last = CarbonImmutable::createFromFormat('!Y-m-d', $to, $timezone);

        if ($last->lessThan($start)) {
            throw ValidationException::withMessages(['to' => 'The end date must be on or after the start date.']);
        }

        if ((int) round($start->diffInDays($last)) + 1 > $this->maxDays()) {
            throw ValidationException::withMessages(['to' => 'A statement can cover at most '.$this->maxDays().' days.']);
        }

        $begin = $start->utc();
        $end = $last->addDay()->utc();
        $limit = max(1, (int) config('subscribers.statement.max_rows', 500));

        $owned = fn (string $model) => $model::query()
            ->where('account_id', $account->id)
            ->where('subscriber_id', $subscriber->getKey());
        $within = fn (Builder $query, string $column) => $query->where($column, '>=', $begin)->where($column, '<', $end);

        $invoices = fn () => $within($owned(Invoice::class), 'issued_at');
        $payments = fn () => $within($owned(Payment::class), 'confirmed_at')
            ->whereIn('status', [PaymentStatus::Confirmed->value, PaymentStatus::Reversed->value]);
        $ledger = fn () => $within($owned(LedgerEntry::class), 'occurred_at');

        $sections = [];

        foreach ([
            'invoices' => [$invoices, 'issued_at', ['package']],
            'payments' => [$payments, 'confirmed_at', ['package', 'invoice']],
            'ledger' => [$ledger, 'occurred_at', []],
        ] as $name => [$query, $column, $with]) {
            $rows = $query()->with($with)->orderBy($column)->orderBy('id')->limit($limit + 1)->get();
            $sections[$name] = ['rows' => $rows->take($limit), 'truncated' => $rows->count() > $limit];
        }

        return [
            'subscriber' => $subscriber->loadMissing('package'),
            'start' => $start,
            'last' => $last,
            'generatedAt' => CarbonImmutable::now($timezone),
            'timezone' => $timezone,
            'limit' => $limit,
            'sections' => $sections,
            'totals' => $withTotals ? [
                'invoiced' => $this->sum($invoices()->where('status', '!=', 'cancelled'), 'total_minor'),
                'received' => $this->sum($payments()->where('status', PaymentStatus::Confirmed->value), 'amount_minor'),
                'ledger' => $this->sum($ledger(), 'amount_minor'),
            ] : null,
        ];
    }

    /** @return list<Money> */
    private function sum(Builder $query, string $column): array
    {
        return $query->toBase()
            ->selectRaw("currency, SUM({$column}) as total")
            ->groupBy('currency')
            ->orderBy('currency')
            ->get()
            ->map(fn ($row) => new Money((int) $row->total, trim((string) $row->currency)))
            ->all();
    }

    private function maxDays(): int
    {
        return max(1, (int) config('subscribers.statement.max_days', 366));
    }

    private function timezone(Account $account): string
    {
        return $account->timezone ?: config('billing.defaults.timezone');
    }
}
