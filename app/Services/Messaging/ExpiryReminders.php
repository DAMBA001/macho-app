<?php

namespace App\Services\Messaging;

use App\Contracts\AuditLogger;
use App\Contracts\Messenger;
use App\Enums\MessageEvent;
use App\Enums\SubscriberStatus;
use App\Models\Account;
use App\Models\Message;
use App\Models\Subscriber;
use App\Services\PlanLimitService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

class ExpiryReminders
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Messenger $messenger,
        private readonly SmsProvider $provider,
        private readonly MessageTemplates $templates,
        private readonly AuditLogger $audit,
        private readonly PlanLimitService $plans,
    ) {}

    /**
     * Reminder lead times in hours, largest first. Accepts a number or a list.
     *
     * @return list<int>
     */
    public function hours(Account $account): array
    {
        $setting = $account->setting('reminder_hours', config('messaging.reminders.default_hours'));
        $max = (int) config('messaging.reminders.max_hours');
        $hours = [];

        foreach (is_array($setting) ? $setting : [$setting] as $value) {
            if (is_numeric($value) && (int) $value > 0) {
                $hours[] = min((int) $value, $max);
            }
        }

        $hours = array_values(array_unique($hours));
        rsort($hours);

        return $hours;
    }

    public function update(int $hours): void
    {
        DB::transaction(function () use ($hours): void {
            $account = Account::query()->lockForUpdate()->findOrFail($this->tenant->require());
            $old = $account->setting('reminder_hours', config('messaging.reminders.default_hours'));

            if (is_numeric($old) && (int) $old === $hours) {
                return;
            }

            $account->settings = array_merge($account->settings ?? [], ['reminder_hours' => $hours]);
            $account->save();

            $this->audit->record('messaging.reminders.updated', $account, ['reminder_hours' => $old], ['reminder_hours' => $hours]);
        });
    }

    /** Queue reminders for the active account's subscribers who expire soon. */
    public function sendDue(): int
    {
        $account = $this->tenant->account();
        $hours = $this->hours($account);

        if ($hours === [] || ! $this->plans->hasAccess($account) || ! $this->provider->available()
            || ! $this->templates->isEnabled(MessageEvent::ExpiryReminder)) {
            return 0;
        }

        $now = CarbonImmutable::now();
        $sent = 0;

        Subscriber::query()
            ->where('account_id', $account->id)
            ->where('status', SubscriberStatus::Active->value)
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->where('expires_at', '>', $now)
            ->where('expires_at', '<=', $now->addHours($hours[0]))
            ->with('package')
            ->chunkById(200, function ($subscribers) use ($hours, $now, $account, &$sent): void {
                foreach ($subscribers as $subscriber) {
                    $lead = $this->leadTime($subscriber, $hours, $now);

                    if ($lead === null) {
                        continue;
                    }

                    $key = "expiry_reminder:{$subscriber->id}:{$subscriber->expires_at->getTimestamp()}:{$lead}";

                    if (Message::query()->where('account_id', $account->id)->where('dedupe_key', $key)->exists()) {
                        continue;
                    }

                    try {
                        if ($this->messenger->notify($subscriber, MessageEvent::ExpiryReminder, [], $key) !== null) {
                            $sent++;
                        }
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            });

        return $sent;
    }

    /** @param  list<int>  $hours */
    private function leadTime(Subscriber $subscriber, array $hours, CarbonImmutable $now): ?int
    {
        $lead = null;

        foreach ($hours as $value) {
            if ($subscriber->expires_at->lessThanOrEqualTo($now->addHours($value))) {
                $lead = $value;
            }
        }

        if ($lead === null) {
            return null;
        }

        // A package no longer than the lead time would be reminded as soon as it starts.
        $package = $subscriber->package;

        if ($package !== null && $package->duration_unit !== null && $package->duration_value > 0) {
            $start = CarbonImmutable::now();
            $length = $package->duration_unit->addTo($start, $package->duration_value)->getTimestamp() - $start->getTimestamp();

            if ($length <= $lead * 3600) {
                return null;
            }
        }

        return $lead;
    }
}
