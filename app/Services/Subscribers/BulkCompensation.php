<?php

namespace App\Services\Subscribers;

use App\Contracts\AuditLogger;
use App\Contracts\SubscriberService;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Previews and applies one compensation run for subscribers chosen on the
 * subscriber list. The audit entry of an applied run marks it as done.
 */
class BulkCompensation
{
    public const ACTION = 'subscribers.bulk_compensated';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly SubscriberService $subscribers,
        private readonly AuditLogger $audit,
    ) {}

    public function maxSubscribers(): int
    {
        return max(1, (int) config('subscribers.bulk.max_subscribers', 100));
    }

    public function maxMinutes(): int
    {
        return (int) config('subscribers.max_compensation_minutes');
    }

    public function problem(Subscriber $subscriber): ?string
    {
        return $subscriber->expires_at === null ? 'No expiry' : null;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, array{subscriber: Subscriber, problem: ?string, next: ?CarbonImmutable}>
     */
    public function preview(array $ids, ?int $minutes = null): Collection
    {
        $now = CarbonImmutable::now('UTC')->startOfSecond();

        return $this->query($ids)
            ->with('package')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(function (Subscriber $subscriber) use ($now, $minutes): array {
                $problem = $this->problem($subscriber);
                $next = null;

                if ($problem === null && $minutes !== null) {
                    $start = $subscriber->expires_at->greaterThan($now) ? $subscriber->expires_at : $now;
                    $next = CarbonImmutable::instance($start)->addMinutes($minutes);
                }

                return ['subscriber' => $subscriber, 'problem' => $problem, 'next' => $next];
            })
            ->values();
    }

    public function applied(string $run): ?AuditLog
    {
        return AuditLog::query()
            ->where('account_id', $this->tenant->require())
            ->where('action', self::ACTION)
            ->where('context->run', $run)
            ->first();
    }

    /**
     * Compensate every listed subscriber in one transaction. Repeating a run
     * changes nothing and reports it as a duplicate.
     *
     * @param  list<int>  $ids
     * @return array{compensated: int, skipped: int, duplicate: bool}
     */
    public function apply(string $run, array $ids, int $minutes, string $note): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === [] || count($ids) > $this->maxSubscribers()) {
            throw ValidationException::withMessages(['subscriber_ids' => 'Choose between 1 and '.$this->maxSubscribers().' subscribers.']);
        }

        if ($minutes < 1 || $minutes > $this->maxMinutes()) {
            throw ValidationException::withMessages(['amount' => 'Compensation must be between 1 and '.$this->maxMinutes().' minutes.']);
        }

        return DB::transaction(function () use ($run, $ids, $minutes, $note): array {
            Account::query()->lockForUpdate()->findOrFail($this->tenant->require());

            if ($this->applied($run) !== null) {
                return ['compensated' => 0, 'skipped' => 0, 'duplicate' => true];
            }

            $compensated = [];

            foreach ($this->query($ids)->orderBy('id')->lockForUpdate()->get() as $subscriber) {
                if ($this->problem($subscriber) !== null) {
                    continue;
                }

                $this->subscribers->compensate($subscriber, $minutes, $note);
                $compensated[] = (int) $subscriber->id;
            }

            $skipped = count($ids) - count($compensated);

            if ($compensated === []) {
                return ['compensated' => 0, 'skipped' => $skipped, 'duplicate' => false];
            }

            $this->audit->record(self::ACTION, null, new: [
                'subscribers' => count($compensated),
                'minutes' => $minutes,
                'note' => $note,
            ], context: [
                'run' => $run,
                'subscriber_ids' => $compensated,
                'skipped' => $skipped,
            ]);

            if ($this->applied($run) === null) {
                throw new RuntimeException('The bulk compensation run could not be recorded.');
            }

            return ['compensated' => count($compensated), 'skipped' => $skipped, 'duplicate' => false];
        });
    }

    /**
     * @param  list<int>  $ids
     * @return Builder<Subscriber>
     */
    private function query(array $ids): Builder
    {
        return Subscriber::query()->where('account_id', $this->tenant->require())->whereKey($ids);
    }
}
