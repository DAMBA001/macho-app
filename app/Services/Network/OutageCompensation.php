<?php

namespace App\Services\Network;

use App\Contracts\AuditLogger;
use App\Contracts\SubscriberService;
use App\Enums\RouterOperationStatus;
use App\Enums\SubscriberStatus;
use App\Models\MikrotikDevice;
use App\Models\RouterOperation;
use App\Models\Subscriber;
use App\Services\Subscribers\SubscriberActionException;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Previews and applies one outage compensation run for selected subscribers
 * of a router. Each run is a RouterOperation keyed by its preview token.
 */
class OutageCompensation
{
    public const OPERATION = 'outage_compensation';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly SubscriberService $subscribers,
        private readonly AuditLogger $audit,
    ) {}

    public function maxSubscribers(): int
    {
        return max(1, (int) config('network.compensation.max_subscribers', 500));
    }

    public function maxMinutes(): int
    {
        return max(1, min(
            (int) config('network.compensation.max_minutes', 60 * 24 * 31),
            (int) config('subscribers.max_compensation_minutes', PHP_INT_MAX),
        ));
    }

    /** @return Builder<Subscriber> */
    public function subscribersOf(MikrotikDevice $router): Builder
    {
        return Subscriber::query()
            ->where('account_id', $this->tenant->require())
            ->where('mikrotik_device_id', $router->id);
    }

    public function problem(Subscriber $subscriber): ?string
    {
        return match (true) {
            $subscriber->status === SubscriberStatus::Blocked => 'Blocked',
            $subscriber->status === SubscriberStatus::Paused => 'Paused',
            $subscriber->expires_at === null => 'No expiry',
            default => null,
        };
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, array{subscriber: Subscriber, problem: ?string, next: ?CarbonImmutable}>
     */
    public function preview(MikrotikDevice $router, array $ids, int $minutes): Collection
    {
        $now = CarbonImmutable::now('UTC')->startOfSecond();

        return $this->subscribersOf($router)
            ->whereKey($ids)
            ->with('package')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(function (Subscriber $subscriber) use ($now, $minutes): array {
                $problem = $this->problem($subscriber);
                $next = null;

                if ($problem === null) {
                    $start = $subscriber->expires_at->greaterThan($now) ? $subscriber->expires_at : $now;
                    $next = CarbonImmutable::instance($start)->addMinutes($minutes);
                }

                return ['subscriber' => $subscriber, 'problem' => $problem, 'next' => $next];
            })
            ->values();
    }

    public function find(MikrotikDevice $router, string $token): ?RouterOperation
    {
        return RouterOperation::query()
            ->where('account_id', $this->tenant->require())
            ->where('mikrotik_device_id', $router->id)
            ->where('operation', self::OPERATION)
            ->where('payload->token', $token)
            ->first();
    }

    /**
     * Apply a previewed run. Repeating the same token never compensates a
     * subscriber twice.
     *
     * @param  list<int>  $ids
     */
    public function apply(MikrotikDevice $router, string $token, array $ids, int $minutes, string $note): RouterOperation
    {
        $accountId = $this->tenant->require();
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === [] || count($ids) > $this->maxSubscribers()) {
            throw ValidationException::withMessages(['subscriber_ids' => 'Choose between 1 and '.$this->maxSubscribers().' subscribers.']);
        }

        if ($minutes < 1 || $minutes > $this->maxMinutes()) {
            throw ValidationException::withMessages(['minutes' => 'Compensation must be between 1 and '.$this->maxMinutes().' minutes.']);
        }

        $run = DB::transaction(function () use ($router, $token, $ids, $minutes, $note, $accountId): RouterOperation {
            $locked = MikrotikDevice::query()->where('account_id', $accountId)->lockForUpdate()->findOrFail($router->id);

            if (($existing = $this->find($locked, $token)) !== null) {
                return $existing;
            }

            $run = RouterOperation::query()->create([
                'account_id' => $accountId,
                'mikrotik_device_id' => $locked->id,
                'user_id' => Auth::guard('web')->id(),
                'operation' => self::OPERATION,
                'status' => RouterOperationStatus::Running,
                'attempts' => 1,
                'started_at' => now(),
                'payload' => ['token' => $token, 'subscriber_ids' => $ids, 'minutes' => $minutes, 'note' => $note],
                'result' => ['compensated' => [], 'skipped' => []],
            ]);

            $this->audit->record('router.compensation_started', $locked, new: [
                'subscribers' => count($ids),
                'minutes' => $minutes,
                'note' => $note,
            ], context: ['operation_id' => $run->id]);

            return $run;
        });

        foreach ($run->payload['subscriber_ids'] as $id) {
            $this->compensateOne($run->id, (int) $id);
        }

        return DB::transaction(function () use ($run, $router): RouterOperation {
            $locked = RouterOperation::query()->lockForUpdate()->findOrFail($run->id);

            if ($locked->status !== RouterOperationStatus::Running) {
                return $locked;
            }

            $result = $locked->result;
            $done = count($result['compensated']);
            $skipped = count($result['skipped']);
            $result['steps'] = ["Compensated {$done} ".($done === 1 ? 'subscriber' : 'subscribers')." with {$locked->payload['minutes']} minutes."];

            if ($skipped > 0) {
                $result['steps'][] = "Skipped {$skipped}.";
            }

            $locked->update([
                'status' => $done > 0 ? RouterOperationStatus::Succeeded : RouterOperationStatus::Failed,
                'result' => $result,
                'error' => $done > 0 ? null : 'No subscriber could be compensated.',
                'finished_at' => now(),
            ]);

            $this->audit->record('router.compensation_applied', $router, context: [
                'operation_id' => $locked->id,
                'compensated' => $done,
                'skipped' => $skipped,
            ]);

            return $locked;
        });
    }

    private function compensateOne(int $runId, int $subscriberId): void
    {
        try {
            DB::transaction(function () use ($runId, $subscriberId): void {
                $run = RouterOperation::query()->lockForUpdate()->findOrFail($runId);
                $result = $run->result;
                $key = (string) $subscriberId;

                if ($run->status !== RouterOperationStatus::Running
                    || isset($result['compensated'][$key])
                    || isset($result['skipped'][$key])) {
                    return;
                }

                $subscriber = Subscriber::query()
                    ->where('account_id', $run->account_id)
                    ->where('mikrotik_device_id', $run->mikrotik_device_id)
                    ->lockForUpdate()
                    ->find($subscriberId);

                $problem = $subscriber === null ? 'No longer on this router' : $this->problem($subscriber);

                if ($problem === null) {
                    $extension = $this->subscribers->compensate($subscriber, (int) $run->payload['minutes'], (string) $run->payload['note']);
                    $result['compensated'][$key] = $extension->id;
                } else {
                    $result['skipped'][$key] = $problem;
                }

                $run->update(['result' => $result]);
            });
        } catch (ValidationException|SubscriberActionException|ModelNotFoundException $exception) {
            $this->skip($runId, $subscriberId, $exception instanceof ModelNotFoundException ? 'Subscriber not found' : $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);
            $this->skip($runId, $subscriberId, 'Could not be compensated');
        }
    }

    private function skip(int $runId, int $subscriberId, string $reason): void
    {
        DB::transaction(function () use ($runId, $subscriberId, $reason): void {
            $run = RouterOperation::query()->lockForUpdate()->findOrFail($runId);
            $result = $run->result;
            $key = (string) $subscriberId;

            if ($run->status !== RouterOperationStatus::Running || isset($result['compensated'][$key]) || isset($result['skipped'][$key])) {
                return;
            }

            $result['skipped'][$key] = $reason;
            $run->update(['result' => $result]);
        });
    }
}
