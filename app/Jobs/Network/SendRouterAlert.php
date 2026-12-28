<?php

namespace App\Jobs\Network;

use App\Contracts\AuditLogger;
use App\Contracts\Messenger;
use App\Data\OutboundMessage;
use App\Enums\AuditSource;
use App\Enums\MessageChannel;
use App\Enums\MessageEvent;
use App\Enums\RouterConnectionStatus;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\RouterStatusEvent;
use App\Services\Network\RouterAlertSettings;
use App\Services\Network\RouterHealth;
use App\Services\Network\RouterOperations;
use App\Services\PlanLimitService;
use App\Services\Security\PlatformMail;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class SendRouterAlert implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 80;

    public function __construct(
        public readonly int $accountId,
        public readonly int $eventId,
    ) {
        $this->onQueue(config('billing.queues.messaging', 'messaging'));
    }

    public function handle(TenantContext $tenant, RouterAlertSettings $settings, PlatformMail $mail, Messenger $messenger, PlanLimitService $plans, AuditLogger $audit): void
    {
        $tenant->runAs($this->accountId, function () use ($tenant, $settings, $mail, $messenger, $plans, $audit): void {
            $event = RouterStatusEvent::query()->where('account_id', $this->accountId)->find($this->eventId);

            if ($event === null || $event->alert_status !== RouterStatusEvent::ALERT_QUEUED) {
                return;
            }

            $online = $event->status === RouterConnectionStatus::Online;
            $outage = $online
                ? RouterStatusEvent::query()->where('mikrotik_device_id', $event->mikrotik_device_id)->where('id', '<', $event->id)->latest('id')->first()
                : null;

            // Let the outage alert go out before its recovery.
            if ($outage?->alert_status === RouterStatusEvent::ALERT_QUEUED && $this->job !== null && $this->job->getConnectionName() !== 'sync' && $this->attempts() < $this->tries) {
                $this->release(15);

                return;
            }

            $claimed = RouterStatusEvent::query()
                ->whereKey($event->id)
                ->where('alert_status', RouterStatusEvent::ALERT_QUEUED)
                ->update(['alert_status' => RouterStatusEvent::ALERT_SENT, 'updated_at' => now()]);

            $router = $event->router;

            if ($claimed !== 1 || $router === null) {
                return;
            }

            $account = $tenant->account();
            $result = ['email' => 0, 'sms' => 0, 'failed' => 0];

            if ($plans->hasAccess($account)) {
                [$subject, $body] = $this->content($account, $router, $event, $outage);

                foreach ($settings->recipients($account) as $recipient) {
                    if ($recipient['email'] !== null) {
                        $message = $mail->message($subject)
                            ->greeting('Hello '.self::plain((string) $recipient['user']->name).',')
                            ->line(self::plain($body))
                            ->action('Open router', route('routers.show', $router->id));

                        $result[$mail->attempt(fn () => $mail->send($recipient['email'], $message)) ? 'email' : 'failed']++;
                    }

                    if ($recipient['phone'] !== null) {
                        try {
                            $messenger->send(new OutboundMessage(
                                channel: MessageChannel::Sms,
                                recipient: $recipient['phone'],
                                body: $body,
                                event: $online ? MessageEvent::RouterOnline : MessageEvent::RouterOffline,
                                dedupeKey: "router-alert:{$event->id}:{$recipient['user']->id}",
                            ));
                            $result['sms']++;
                        } catch (ValidationException) {
                            $result['failed']++;
                        } catch (Throwable $exception) {
                            report($exception);
                            $result['failed']++;
                        }
                    }
                }
            }

            $event->refresh()->update(['alert_result' => $result]);

            $audit->record('router.alert_sent', $router, context: ['status_event_id' => $event->id, 'status' => $event->status->value] + $result, source: AuditSource::System);
        });
    }

    /** Keep names from being read as Markdown in the email. */
    private static function plain(string $text): string
    {
        return str_replace(['[', ']', '<', '>'], ['(', ')', '', ''], $text);
    }

    /** @return array{string, string} */
    private function content(Account $account, MikrotikDevice $router, RouterStatusEvent $event, ?RouterStatusEvent $outage): array
    {
        $workspace = Str::limit($account->displayName(), 40, '');
        $name = Str::limit((string) $router->name, 50);
        $at = $event->occurred_at->setTimezone(RouterOperations::timezone($account->timezone))->format('j M H:i');

        if ($event->status === RouterConnectionStatus::Offline) {
            return ["Router offline: {$name}", "{$workspace}: router {$name} went offline at {$at}."];
        }

        $body = "{$workspace}: router {$name} is back online at {$at}.";

        if ($outage !== null) {
            $body .= ' It was down for '.RouterHealth::duration($event->occurred_at->getTimestamp() - $outage->occurred_at->getTimestamp()).'.';
        }

        return ["Router back online: {$name}", $body];
    }
}
