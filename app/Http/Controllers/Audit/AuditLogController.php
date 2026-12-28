<?php

namespace App\Http\Controllers\Audit;

use App\Enums\AuditSource;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Services\Audit\AuditEntryPresenter;
use App\Services\Audit\AuditLogQuery;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AuditLogController extends Controller
{
    private const FILTERS = ['action', 'record_type', 'user_id', 'source', 'from', 'to'];

    public function __construct(
        private readonly AuditLogQuery $logs,
        private readonly AuditEntryPresenter $presenter,
        private readonly TenantContext $tenant,
    ) {}

    public function index(Request $request): View
    {
        $account = $this->account();
        $timezone = $this->timezone($account);

        $filters = $request->validate([
            'action' => ['nullable', 'string', 'max:64'],
            'record_type' => ['nullable', 'string', 'max:255'],
            'user_id' => ['nullable', 'integer', 'min:1', 'max:999999999999999999', Rule::exists('users', 'id')->where('account_id', $account->id)],
            'source' => ['nullable', Rule::enum(AuditSource::class)],
            'from' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01', 'after_or_equal:from'],
        ], [
            'to.after_or_equal' => 'The end date must be on or after the start date.',
        ]);

        $filters = array_filter($filters, fn ($value) => filled($value));

        $actions = $this->logs->actions();
        if (isset($filters['action']) && ! in_array($filters['action'], $actions, true)) {
            $actions[] = $filters['action'];
        }

        $types = $this->logs->recordTypes();
        if (isset($filters['record_type']) && ! in_array($filters['record_type'], $types, true)) {
            $types[] = $filters['record_type'];
        }

        return view('audit.index', [
            'entries' => $this->logs->filtered($filters, $timezone)
                ->with('user')
                ->latest('created_at')
                ->latest('id')
                ->paginate(max(1, (int) config('subscribers.audit.per_page', 25)))
                ->appends($filters),
            'filters' => $filters,
            'actions' => collect($actions)->mapWithKeys(fn (string $action) => [$action => AuditEntryPresenter::action($action)])->sort(),
            'recordTypes' => collect($types)->mapWithKeys(fn (string $type) => [$type => AuditEntryPresenter::recordType($type)])->sort(),
            'operators' => $this->logs->operators(),
            'sources' => AuditSource::cases(),
            'presenter' => $this->presenter,
            'timezone' => $timezone,
        ]);
    }

    public function show(Request $request, int $entry): View
    {
        $timezone = $this->timezone($this->account());
        $log = $this->logs->entries()->with('user')->findOrFail($entry);

        $back = array_filter(Arr::only($request->query(), [...self::FILTERS, 'page']), fn ($value) => is_string($value) && $value !== '');

        return view('audit.show', [
            'entry' => $log,
            'changes' => $this->presenter->changes($log, $timezone),
            'context' => $this->presenter->context($log, $timezone),
            'subjectLink' => $this->presenter->link($log, $request->user()),
            'back' => route('audit.index', $back),
            'timezone' => $timezone,
        ]);
    }

    private function account(): Account
    {
        abort_if($this->tenant->id() === null, 403);

        return $this->tenant->account();
    }

    private function timezone(Account $account): string
    {
        return $account->timezone ?: config('billing.defaults.timezone');
    }
}
