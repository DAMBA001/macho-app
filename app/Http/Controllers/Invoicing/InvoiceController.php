<?php

namespace App\Http\Controllers\Invoicing;

use App\Contracts\InvoiceService;
use App\Data\InvoiceLine;
use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Subscriber;
use App\Services\Invoicing\BillingDocuments;
use App\Services\Invoicing\InvoiceManager;
use App\Services\Invoicing\InvoicingSettings;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

class InvoiceController extends Controller
{
    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly InvoiceManager $manager,
        private readonly InvoicingSettings $settings,
        private readonly BillingDocuments $documents,
    ) {}

    public function index(Request $request): View
    {
        $account = $this->settings->account();
        $timezone = $this->settings->timezone($account);
        $currency = $this->settings->currency($account);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['open', ...array_column(InvoiceStatus::cases(), 'value')])],
            'kind' => ['nullable', Rule::in(['renewal', 'manual'])],
            'subscriber_id' => ['nullable', 'integer', $this->owned($account)],
            'from' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
        ]);

        $query = $this->filtered($filters, $timezone);
        $canViewRevenue = $request->user()->can(Permission::RevenueView->value);

        $totals = (clone $query)
            ->where('currency', $currency)
            ->selectRaw('status, COUNT(*) as aggregate_count, COALESCE(SUM(paid_minor), 0) as paid_sum, COALESCE(SUM(CASE WHEN total_minor > paid_minor THEN total_minor - paid_minor ELSE 0 END), 0) as due_sum')
            ->groupBy('status')
            ->toBase()
            ->get()
            ->keyBy('status');

        $count = fn (array $statuses) => (int) $totals->only($statuses)->sum('aggregate_count');
        $sum = fn (array $statuses, string $column) => $canViewRevenue
            ? new Money((int) $totals->only($statuses)->sum($column), $currency)
            : null;

        return view('invoicing.index', [
            'invoices' => $query->with(['subscriber', 'package'])->latest('id')->paginate((int) config('invoicing.per_page'))->withQueryString(),
            'filters' => $filters,
            'subscriber' => filled($filters['subscriber_id'] ?? null) ? Subscriber::withTrashed()->find($filters['subscriber_id']) : null,
            'statuses' => InvoiceStatus::cases(),
            'summary' => [
                'open_count' => $count(Invoice::openStatuses()),
                'open_total' => $sum(Invoice::openStatuses(), 'due_sum'),
                'overdue_count' => $count([InvoiceStatus::Overdue->value]),
                'overdue_total' => $sum([InvoiceStatus::Overdue->value], 'due_sum'),
                'paid_count' => $count([InvoiceStatus::Paid->value]),
                'paid_total' => $sum(array_column(InvoiceStatus::cases(), 'value'), 'paid_sum'),
            ],
            'timezone' => $timezone,
        ]);
    }

    public function create(Request $request): View
    {
        $account = $this->settings->account();
        $options = $this->settings->for($account);

        $data = $request->validate([
            'subscriber_id' => ['nullable', 'integer', $this->owned($account)->whereNull('deleted_at')],
        ]);

        $selected = filled($data['subscriber_id'] ?? null) ? Subscriber::query()->find($data['subscriber_id']) : null;

        $subscribers = Subscriber::query()->orderBy('name')->limit(500)->get(['id', 'account_id', 'account_number', 'name']);

        if ($selected !== null && ! $subscribers->contains('id', $selected->id)) {
            $subscribers->prepend($selected);
        }

        $timezone = $this->settings->timezone($account);

        return view('invoicing.create', [
            'selected' => $selected,
            'subscriberOptions' => $subscribers->map(fn (Subscriber $s) => ['number' => $s->account_number, 'name' => $s->name])->values()->all(),
            'currency' => $this->settings->currency($account),
            'taxRate' => InvoicingSettings::percent($options['tax_rate_bps']),
            'defaultDue' => $this->manager->defaultDueAt($account)->setTimezone($timezone)->toDateString(),
            'today' => now($timezone)->toDateString(),
            'maxLines' => (int) config('invoicing.max_lines'),
        ]);
    }

    public function preview(Request $request): View
    {
        $account = $this->settings->account();
        $draft = $this->draftFrom($request, $account);
        $totals = $this->manager->totals($draft['lines'], $account);

        return view('invoicing.preview', [
            'draft' => $draft,
            'totals' => $totals,
            'brand' => $this->documents->brand($account),
            'submissionToken' => (string) Str::uuid(),
        ]);
    }

    /** Return from the preview to the form with the draft filled in. */
    public function draft(Request $request): RedirectResponse
    {
        return redirect()->route('invoices.create')->withInput($request->only(['account_number', 'due_date', 'notes', 'lines']));
    }

    public function store(Request $request): RedirectResponse
    {
        $account = $this->settings->account();

        try {
            $draft = $this->draftFrom($request, $account);
            $data = $request->validate([
                'submission_token' => ['required', 'uuid'],
                'tax_rate_bps' => ['required', 'integer', 'min:0', 'max:10000'],
            ]);

            $totals = $this->manager->totals($draft['lines'], $account);

            if ((int) $data['tax_rate_bps'] !== $totals['tax_rate_bps']) {
                throw ValidationException::withMessages(['lines' => 'The tax rate changed after this preview. Review the invoice again before issuing it.']);
            }

            $key = 'invoicing:issue:'.$account->id.':'.$data['submission_token'];

            $invoice = Cache::lock($key.':lock', 30)->block(10, function () use ($key, $draft) {
                $id = Cache::get($key);

                if ($id !== null && ($existing = Invoice::query()->find($id))) {
                    return $existing;
                }

                $invoice = $this->invoices->create($draft['subscriber'], $draft['lines'], $draft['due_at'], $draft['notes']);
                Cache::put($key, $invoice->id, now()->addDay());

                return $invoice;
            });
        } catch (ValidationException $e) {
            return redirect()->route('invoices.create')
                ->withInput($request->only(['account_number', 'due_date', 'notes', 'lines']))
                ->withErrors($e->errors());
        } catch (LockTimeoutException) {
            return redirect()->route('invoices.index')->with('error', 'This invoice is still being issued. Check the list before trying again.');
        }

        return redirect()->route('invoices.show', $invoice)->with('success', "Invoice {$invoice->number} issued.");
    }

    public function renewal(Request $request): RedirectResponse
    {
        $data = $request->validate(['renewal_account_number' => ['required', 'string', 'max:32']]);
        $subscriber = $this->subscriberByNumber($data['renewal_account_number'], 'renewal_account_number');

        try {
            $invoice = $this->invoices->createRenewal($subscriber);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['renewal_account_number' => $e->validator->errors()->first()]);
        }

        return redirect()->route('invoices.show', $invoice)->with('success', $invoice->wasRecentlyCreated
            ? "Renewal invoice {$invoice->number} issued."
            : "This subscriber already has an open renewal invoice, {$invoice->number}.");
    }

    public function show(Request $request, Invoice $invoice): View
    {
        $account = $this->settings->account();
        $invoice->load(['subscriber', 'package', 'items' => fn ($items) => $items->orderBy('id')]);
        $user = $request->user();

        $payments = $user->can(Permission::PaymentsView->value)
            ? $invoice->payments()->latest('id')->get()
            : collect();

        $notices = AuditLog::query()
            ->where('subject_type', $invoice->getMorphClass())
            ->where('subject_id', $invoice->id)
            ->whereIn('action', ['invoice.late_payment', 'invoice.overpaid', 'invoice.renewal_skipped'])
            ->latest('id')
            ->limit(10)
            ->get();

        return view('invoicing.show', [
            'invoice' => $invoice,
            'payments' => $payments,
            'notices' => $notices,
            'brand' => $this->documents->brand($account),
            'timezone' => $this->settings->timezone($account),
            'submissionToken' => (string) Str::uuid(),
        ]);
    }

    public function pdf(Invoice $invoice): Response
    {
        return $this->documents->invoicePdf($invoice, $this->settings->account());
    }

    public function cancel(Invoice $invoice): RedirectResponse
    {
        try {
            $this->invoices->cancel($invoice);
        } catch (ValidationException $e) {
            return redirect()->route('invoices.show', $invoice)->with('error', $e->validator->errors()->first());
        }

        return redirect()->route('invoices.show', $invoice)->with('success', "Invoice {$invoice->number} cancelled.");
    }

    /** @return array{subscriber: Subscriber, lines: list<InvoiceLine>, due_date: string, due_at: CarbonImmutable, notes: ?string} */
    private function draftFrom(Request $request, Account $account): array
    {
        $timezone = $this->settings->timezone($account);
        $currency = $this->settings->currency($account);
        $today = now($timezone)->toDateString();

        $data = $request->validate([
            'account_number' => ['required', 'string', 'max:32'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$today, 'before:2100-01-01'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:'.config('invoicing.max_lines')],
            'lines.*' => ['array'],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:'.config('invoicing.max_quantity')],
            'lines.*.unit_price' => ['required', 'string', 'max:24'],
        ], [
            'due_date.after_or_equal' => 'Choose today or a later due date.',
            'lines.*.description.required' => 'Describe each line.',
            'lines.*.quantity.required' => 'Enter a quantity for each line.',
            'lines.*.unit_price.required' => 'Enter a price for each line.',
        ], [
            'account_number' => 'subscriber account number',
        ]);

        $subscriber = $this->subscriberByNumber($data['account_number'], 'account_number');
        $lines = [];

        foreach (array_values($data['lines']) as $index => $line) {
            try {
                $price = Money::fromDecimal(str_replace(',', '', $line['unit_price']), $currency);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(["lines.{$index}.unit_price" => $e->getMessage()]);
            }

            $lines[] = new InvoiceLine(trim($line['description']), $price, (int) $line['quantity']);
        }

        $notes = trim((string) ($data['notes'] ?? ''));

        return [
            'subscriber' => $subscriber,
            'lines' => $lines,
            'due_date' => $data['due_date'],
            'due_at' => CarbonImmutable::createFromFormat('!Y-m-d', $data['due_date'], $timezone)->endOfDay()->startOfSecond()->utc(),
            'notes' => $notes === '' ? null : $notes,
        ];
    }

    private function subscriberByNumber(string $number, string $field): Subscriber
    {
        $matches = Subscriber::query()->whereRaw('LOWER(account_number) = ?', [Str::lower(trim($number))])->limit(2)->get();

        if ($matches->count() !== 1) {
            throw ValidationException::withMessages([$field => 'No subscriber has this account number.']);
        }

        return $matches->first();
    }

    private function filtered(array $filters, string $timezone): Builder
    {
        $query = Invoice::query();
        $status = $filters['status'] ?? null;

        if ($status === 'open') {
            $query->open();
        } elseif (filled($status)) {
            $query->where('status', $status);
        }

        if (filled($filters['kind'] ?? null)) {
            $query->where('renews_service', $filters['kind'] === 'renewal');
        }

        if (filled($filters['subscriber_id'] ?? null)) {
            $query->where('subscriber_id', $filters['subscriber_id']);
        }

        if (filled($filters['from'] ?? null)) {
            $query->where('issued_at', '>=', CarbonImmutable::createFromFormat('!Y-m-d', $filters['from'], $timezone)->utc());
        }

        if (filled($filters['to'] ?? null)) {
            $query->where('issued_at', '<', CarbonImmutable::createFromFormat('!Y-m-d', $filters['to'], $timezone)->addDay()->utc());
        }

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($search)).'%';

            $query->where(function (Builder $query) use ($term) {
                $query->whereRaw("LOWER(invoices.number) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereHas('subscriber', function (Builder $subscriber) use ($term) {
                        $subscriber->where(function (Builder $subscriber) use ($term) {
                            foreach (['name', 'account_number', 'username', 'phone'] as $column) {
                                $subscriber->orWhereRaw("LOWER(subscribers.{$column}) LIKE ? ESCAPE '!'", [$term]);
                            }
                        });
                    });
            });
        }

        return $query;
    }

    private function owned(Account $account): mixed
    {
        return Rule::exists('subscribers', 'id')->where('account_id', $account->id);
    }
}
