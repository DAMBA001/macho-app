<?php

namespace App\Services\Reporting;

use App\Contracts\AuditLogger;
use App\Enums\AuditSource;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Account;
use App\Models\User;
use App\Services\PlanLimitService;
use App\Services\Security\PlatformMail;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Throwable;

class DailySalesReport
{
    public function __construct(
        private readonly ReportingWorkspace $workspace,
        private readonly ReportQueries $queries,
        private readonly PlatformMail $mail,
        private readonly AuditLogger $audit,
        private readonly PlanLimitService $plans,
    ) {}

    /** @return list<string> */
    public static function eligibleRoles(): array
    {
        return array_values(array_map(
            fn (Role $role) => $role->value,
            array_filter(Role::cases(), fn (Role $role) => $role->allows(Permission::RevenueView)),
        ));
    }

    /** @return Collection<int, User> */
    public function eligibleStaff(Account $account): Collection
    {
        return User::query()
            ->where('account_id', $account->id)
            ->where('is_active', true)
            ->whereIn('role', self::eligibleRoles())
            ->orderBy('name')
            ->get(['id', 'account_id', 'name', 'email', 'role', 'is_active'])
            ->filter(fn (User $user) => $user->can(Permission::RevenueView->value) && filled($user->email))
            ->values();
    }

    /** @return list<int> */
    public function recipientIds(Account $account): array
    {
        $stored = $account->setting('reporting.daily_sales_recipients', []);

        if (! is_array($stored)) {
            return [];
        }

        return array_values(array_unique(array_map('intval', array_filter($stored, 'is_numeric'))));
    }

    public function hour(Account $account): int
    {
        $hour = $account->setting('reporting.daily_sales_hour');

        return is_numeric($hour) && (int) $hour >= 0 && (int) $hour <= 23
            ? (int) $hour
            : (int) config('reporting.daily_sales.hour', 7);
    }

    /** @return Collection<int, User> */
    public function recipients(Account $account): Collection
    {
        $ids = $this->recipientIds($account);

        if ($ids === []) {
            return new Collection;
        }

        return $this->eligibleStaff($account)->filter(fn (User $user) => in_array((int) $user->id, $ids, true))->values();
    }

    /** @param  list<int>  $recipientIds */
    public function update(array $recipientIds, int $hour): void
    {
        $accountId = $this->workspace->account()->id;

        DB::transaction(function () use ($accountId, $recipientIds, $hour): void {
            $account = Account::query()->lockForUpdate()->findOrFail($accountId);
            $allowed = $this->eligibleStaff($account)->map(fn (User $user) => (int) $user->id)->all();

            $ids = array_values(array_intersect(array_unique(array_map('intval', $recipientIds)), $allowed));
            sort($ids);

            $old = ['daily_sales_recipients' => $this->recipientIds($account), 'daily_sales_hour' => $this->hour($account)];
            $new = ['daily_sales_recipients' => $ids, 'daily_sales_hour' => $hour];

            if ($old === $new) {
                return;
            }

            $this->store($account, $new);
            $this->audit->record('reporting.daily_sales.updated', $account, $old, $new);
        });
    }

    /** The date whose report is due now, or null when nothing is due. */
    public function dueDate(Account $account): ?string
    {
        if ($this->recipientIds($account) === []) {
            return null;
        }

        $now = ReportingWorkspace::now($account);

        if ($now->hour < $this->hour($account)) {
            return null;
        }

        $date = $now->subDay()->toDateString();
        $sent = $account->setting('reporting.daily_sales_sent_for');

        return is_string($sent) && $sent >= $date ? null : $date;
    }

    /** Send the due report for the active account. Returns how many emails went out. */
    public function sendDue(): int
    {
        $account = $this->workspace->account();

        if ($this->dueDate($account) === null || ! $this->plans->hasAccess($account)) {
            return 0;
        }

        $claim = DB::transaction(function () use ($account): ?array {
            $locked = Account::query()->lockForUpdate()->findOrFail($account->id);
            $date = $this->dueDate($locked);

            if ($date === null) {
                return null;
            }

            $recipients = $this->recipients($locked);

            if ($recipients->isEmpty()) {
                return null;
            }

            $previous = $locked->setting('reporting.daily_sales_sent_for');
            $this->store($locked, ['daily_sales_sent_for' => $date]);

            return [$locked, $date, $previous, $recipients];
        });

        if ($claim === null) {
            return 0;
        }

        [$account, $date, $previous, $recipients] = $claim;
        $sent = [];

        try {
            $period = new ReportPeriod($date, $date, ReportingWorkspace::timezone($account));
            $report = [
                'period' => $period,
                'summary' => $this->queries->revenueSummary($period),
                'methods' => $this->queries->paymentMethods($period),
                'packages' => $this->queries->topPackages($period, 5),
                'routers' => $this->queries->routers($period),
                'subscribers' => $this->queries->newSubscriberCount($period),
            ];

            foreach ($recipients as $recipient) {
                try {
                    $this->mail->send($recipient->email, $this->message($account, $recipient, $report));
                    $sent[] = (int) $recipient->id;
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        } finally {
            if ($sent === []) {
                $this->release($account, $date, $previous);
            }
        }

        if ($sent !== []) {
            $this->audit->record('reporting.daily_sales.sent', $account, context: ['date' => $date, 'recipients' => $sent], source: AuditSource::System);
        }

        return count($sent);
    }

    private function release(Account $account, string $date, mixed $previous): void
    {
        DB::transaction(function () use ($account, $date, $previous): void {
            $locked = Account::query()->lockForUpdate()->findOrFail($account->id);

            if ($locked->setting('reporting.daily_sales_sent_for') === $date) {
                $this->store($locked, ['daily_sales_sent_for' => $previous]);
            }
        });
    }

    private function message(Account $account, User $recipient, array $report): MailMessage
    {
        $day = $report['period']->from->format('l, j F Y');
        $summary = $report['summary'];
        $workspace = self::plain($account->displayName());

        $message = $this->mail->message("Daily sales for {$workspace}: ".$report['period']->from->format('j M Y'))
            ->greeting('Hello '.self::plain($recipient->name).',')
            ->line("Sales for {$workspace} on {$day}.")
            ->line('Revenue: '.$summary['revenue']->format())
            ->line('Payments: '.number_format($summary['payments']));

        if ($summary['reversals'] > 0) {
            $message->line('Reversals: '.number_format($summary['reversals']).' ('.$summary['reversed']->format().')');
        }

        if ($recipient->can(Permission::SubscribersView->value)) {
            $message->line('New subscribers: '.number_format($report['subscribers']));
        }

        $sections = [
            'Payment methods' => array_map(fn (array $row) => [$row['label'], $row], $report['methods']),
            'Top packages' => array_map(fn (array $row) => [$row['name'], $row], $report['packages']),
            'Payments per router' => array_map(fn (array $row) => [$row['name'], $row], array_slice($report['routers'], 0, 10)),
        ];

        foreach ($sections as $title => $rows) {
            if ($rows === []) {
                continue;
            }

            $message->line($title.': '.implode('; ', array_map(
                fn (array $entry) => self::plain($entry[0]).' '.$entry[1]['total']->format().' ('.number_format($entry[1]['payments']).')',
                $rows,
            )));
        }

        if (Route::has('analytics.index') && $recipient->can(Permission::ReportsView->value)) {
            $date = $report['period']->from->toDateString();
            $message->action('Open analytics', route('analytics.index', ['from' => $date, 'to' => $date]));
        }

        return $message->line('You receive this email because you were chosen on the analytics page.');
    }

    /** Keep stored names from being read as Markdown in the email. */
    private static function plain(string $value): string
    {
        return Str::of($value)->replace(['[', ']', '<', '>', '`', '\\'], ' ')->squish()->toString();
    }

    /** @param  array<string, mixed>  $changes */
    private function store(Account $account, array $changes): void
    {
        $settings = $account->settings ?? [];
        $module = is_array($settings['reporting'] ?? null) ? $settings['reporting'] : [];
        $settings['reporting'] = array_merge($module, $changes);

        $account->settings = $settings;
        $account->save();
    }
}
