<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Expense;
use App\Models\Site;
use App\Services\Operations\ExpenseLedger;
use App\Services\Operations\ExpenseReceipts;
use App\Services\Operations\OperationsWorkspace;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExpenseController extends Controller
{
    private const DATE = ['date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'];

    public function __construct(
        private readonly OperationsWorkspace $workspace,
        private readonly ExpenseLedger $ledger,
        private readonly ExpenseReceipts $receipts,
    ) {}

    public function index(Request $request): View
    {
        $account = $this->workspace->account();
        $timezone = $this->workspace->timezone($account);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:32'],
            'method' => ['nullable', 'string', 'max:24'],
            'site_id' => ['nullable', 'integer', 'min:1', 'max:999999999999999999', $this->site($account)],
            'receipt' => ['nullable', Rule::in(['with', 'without'])],
            'from' => ['nullable', ...self::DATE],
            'to' => ['nullable', ...self::DATE, ...($request->filled('from') ? ['after_or_equal:from'] : [])],
            'period' => ['nullable', Rule::in(array_keys(ExpenseLedger::PERIODS))],
        ], [
            'to.after_or_equal' => 'The end date must be on or after the start date.',
        ]);

        $period = $filters['period'] ?? 'month';
        $query = $this->ledger->filtered($filters, $timezone);

        return view('operations.expenses.index', [
            'expenses' => (clone $query)->with(['site', 'recorder'])
                ->orderByDesc('incurred_at')->orderByDesc('id')
                ->paginate((int) config('operations.per_page'))->withQueryString(),
            'summary' => $this->ledger->totals($query, $account, $period),
            'filters' => $filters,
            'period' => $period,
            'periods' => ExpenseLedger::PERIODS,
            'categories' => config('operations.expenses.categories'),
            'methods' => config('operations.expenses.methods'),
            'sites' => $this->sites(),
            'timezone' => $timezone,
            'today' => $this->workspace->today($account),
        ]);
    }

    public function create(): View
    {
        $account = $this->workspace->account();

        return view('operations.expenses.form', $this->formData($account, new Expense([
            'currency' => $this->workspace->currency($account),
            'category' => 'other',
            'method' => 'cash',
        ])));
    }

    public function store(Request $request): RedirectResponse
    {
        $account = $this->workspace->account();
        $values = $this->validated($request, $account, null);

        $expense = $this->ledger->create($values, $request->user(), $request->file('receipt'));

        return redirect()->route('expenses.show', $expense)->with('success', 'Expense recorded.');
    }

    public function show(Expense $expense): View
    {
        $account = $this->workspace->account();

        return view('operations.expenses.show', [
            'expense' => $expense->load(['site', 'recorder']),
            'timezone' => $this->workspace->timezone($account),
        ]);
    }

    public function edit(Expense $expense): View
    {
        return view('operations.expenses.form', $this->formData($this->workspace->account(), $expense));
    }

    public function update(Request $request, Expense $expense): RedirectResponse
    {
        $account = $this->workspace->account();
        $values = $this->validated($request, $account, $expense);

        $this->ledger->update($expense, $values, $request->file('receipt'), $request->boolean('remove_receipt'));

        return redirect()->route('expenses.show', $expense)->with('success', 'Expense updated.');
    }

    public function destroy(Expense $expense): RedirectResponse
    {
        $this->ledger->delete($expense);

        return redirect()->route('expenses.index')->with('success', 'Expense deleted.');
    }

    public function receipt(Request $request, Expense $expense): StreamedResponse
    {
        return $this->receipts->response($expense, $request->boolean('download'));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Account $account, ?Expense $expense): array
    {
        $timezone = $this->workspace->timezone($account);
        $categories = array_keys($this->options('categories', $expense?->category));
        $methods = array_keys($this->options('methods', $expense?->method));
        $limit = $this->receipts->maxKilobytes();

        $data = $request->validate([
            'category' => ['required', 'string', Rule::in($categories)],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'string', 'max:24'],
            'method' => ['required', 'string', Rule::in($methods)],
            'reference' => ['nullable', 'string', 'max:128'],
            'incurred_on' => ['required', ...self::DATE],
            'site_id' => ['nullable', 'integer', 'min:1', 'max:999999999999999999', $this->site($account)],
            'receipt' => [
                'nullable', 'file', 'max:'.$limit,
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value instanceof UploadedFile && $value->isValid() && $this->receipts->mimeOf($value) === null) {
                        $fail('Upload a JPEG, PNG or WebP image, or a PDF.');
                    }
                },
            ],
            'remove_receipt' => ['nullable', 'boolean'],
        ], [
            'receipt.max' => "The receipt must be {$limit} KB or smaller.",
        ], [
            'incurred_on' => 'date',
            'site_id' => 'site',
        ]);

        $currency = $expense?->currency ?? $this->workspace->currency($account);
        $amount = $this->workspace->money($data['amount'], $currency, 'amount', positive: true);

        $incurred = $expense && $expense->incurred_at->setTimezone($timezone)->toDateString() === $data['incurred_on']
            ? $expense->incurred_at
            : $this->workspace->startOfDay($data['incurred_on'], $timezone);

        $reference = trim((string) ($data['reference'] ?? ''));

        return [
            'category' => $data['category'],
            'description' => trim($data['description']),
            'amount_minor' => $amount->minor,
            'method' => $data['method'],
            'reference' => $reference === '' ? null : $reference,
            'incurred_at' => $incurred,
            'site_id' => filled($data['site_id'] ?? null) ? (int) $data['site_id'] : null,
        ];
    }

    /** @return array<string, mixed> */
    private function formData(Account $account, Expense $expense): array
    {
        $timezone = $this->workspace->timezone($account);

        return [
            'expense' => $expense,
            'currency' => $expense->currency,
            'values' => [
                'category' => $expense->category,
                'description' => $expense->description,
                'amount' => $expense->exists ? $expense->amount()->toDecimal() : '',
                'method' => $expense->method,
                'reference' => $expense->reference,
                'incurred_on' => $expense->exists ? $expense->incurred_at->setTimezone($timezone)->toDateString() : $this->workspace->today($account),
                'site_id' => $expense->site_id,
            ],
            'categories' => $this->options('categories', $expense->category),
            'methods' => $this->options('methods', $expense->method),
            'sites' => $this->sites(),
            'maxKilobytes' => $this->receipts->maxKilobytes(),
        ];
    }

    /** @return array<string, string> */
    private function options(string $group, ?string $current): array
    {
        $options = (array) config("operations.expenses.{$group}");

        if (filled($current) && ! array_key_exists($current, $options)) {
            $options[$current] = OperationsWorkspace::label("expenses.{$group}", $current);
        }

        return $options;
    }

    private function sites()
    {
        return Site::query()->orderBy('name')->get(['id', 'account_id', 'name']);
    }

    private function site(Account $account): mixed
    {
        return Rule::exists('sites', 'id')->where('account_id', $account->id);
    }
}
