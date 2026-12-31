<?php

namespace App\Jobs\Sessions;

use App\Contracts\AuditLogger;
use App\Contracts\SubscriberService;
use App\Enums\AuditSource;
use App\Enums\SubscriberStatus;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Throwable;

class ResumePausedSubscribers implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public int $uniqueFor = 120;

    public function __construct(public readonly int $accountId)
    {
        $this->onQueue(config('billing.queues.default', 'default'));
    }

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    public function handle(TenantContext $tenant, SubscriberService $service, AuditLogger $audit): void
    {
        $tenant->runAs($this->accountId, function () use ($service, $audit): void {
            self::due()->where('account_id', $this->accountId)->chunkById(100, function ($subscribers) use ($service, $audit): void {
                foreach ($subscribers as $subscriber) {
                    try {
                        DB::transaction(function () use ($subscriber, $service, $audit): void {
                            $locked = self::due()
                                ->where('account_id', $this->accountId)
                                ->whereKey($subscriber->id)
                                ->lockForUpdate()
                                ->first();

                            if ($locked === null) {
                                return;
                            }

                            $until = $locked->paused_until->utc()->toIso8601String();
                            $service->resume($locked);

                            $audit->record('subscriber.pause_ended', $locked, [], [], ['paused_until' => $until], AuditSource::System);
                        });
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            });
        });
    }

    public static function dispatchAll(TenantContext $tenant): void
    {
        $accounts = $tenant->acrossAccounts(fn () => self::due()->distinct()->pluck('account_id'));

        foreach ($accounts as $accountId) {
            self::dispatch((int) $accountId);
        }
    }

    /** @return Builder<Subscriber> */
    private static function due(): Builder
    {
        return Subscriber::query()
            ->where('status', SubscriberStatus::Paused->value)
            ->whereNotNull('paused_until')
            ->where('paused_until', '<=', CarbonImmutable::now('UTC'));
    }
}
