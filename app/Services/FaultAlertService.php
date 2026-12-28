<?php

namespace App\Services;

use App\Models\FaultAlertDelivery;
use App\Models\FaultNotificationRule;
use App\Models\NetworkFaultEvent;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class FaultAlertService
{
    public const SEVERITIES = ['info', 'low', 'medium', 'high', 'critical'];
    public const SCOPES = ['gateway', 'uplink', 'lan_port', 'downstream_chain', 'ap_or_cpe', 'client_churn', 'unknown'];
    public const CHANNELS = ['in_app', 'log', 'email_placeholder', 'sms_placeholder', 'webhook_placeholder'];

    public function __construct(
        private readonly AlertService $alerts
    ) {
    }

    public function evaluate(NetworkFaultEvent $event): Collection
    {
        if (! app(PlanLimitService::class)->allowsForAccountId((int) $event->account_id, 'alerts')) {
            return collect();
        }

        $event->loadMissing(['site', 'mikrotikDevice']);
        $deliveryType = $event->status === 'resolved' ? 'fault_resolved' : 'fault_open';
        $rules = $this->rulesForEvent($event);

        return $rules
            ->flatMap(fn (object $rule) => $this->evaluateRule($event, $rule, $deliveryType))
            ->values();
    }

    public function processPending(?callable $line = null): array
    {
        $summary = [
            'pending_placeholders' => 0,
            'processed' => 0,
        ];

        app(TenantContext::class)->acrossAccounts(fn () => FaultAlertDelivery::query()
            ->where('status', 'pending')
            ->latest()
            ->limit(100)
            ->get())
            ->each(function (FaultAlertDelivery $delivery) use (&$summary, $line): void {
                $summary['pending_placeholders']++;
                $line && $line('Pending placeholder delivery #' . $delivery->id . ' on ' . $delivery->channel . ': no external provider is connected.');
            });

        return $summary;
    }

    public function defaultRuleFor(NetworkFaultEvent $event): object
    {
        return (object) [
            'id' => null,
            'name' => 'Default fault alert rule',
            'enabled' => true,
            'min_severity' => 'medium',
            'scopes_json' => ['gateway', 'uplink', 'lan_port', 'downstream_chain', 'ap_or_cpe'],
            'channels_json' => ['in_app'],
            'cooldown_minutes' => 30,
            'notify_resolved' => true,
            'recipients_json' => null,
        ];
    }

    private function rulesForEvent(NetworkFaultEvent $event): Collection
    {
        $candidates = FaultNotificationRule::query()
            ->where('account_id', $event->account_id)
            ->where(function ($query) use ($event) {
                $query->whereNull('site_id')
                    ->orWhere('site_id', $event->site_id);
            })
            ->where(function ($query) use ($event) {
                $query->whereNull('mikrotik_device_id')
                    ->orWhere('mikrotik_device_id', $event->mikrotik_device_id);
            })
            ->orderByRaw('site_id is null')
            ->orderByRaw('mikrotik_device_id is null')
            ->get();

        if ($candidates->isEmpty()) {
            $default = $this->defaultRuleFor($event);

            return $this->ruleMatchesEvent($default, $event) ? collect([$default]) : collect();
        }

        return $candidates
            ->filter(fn (FaultNotificationRule $rule) => $rule->enabled && $this->ruleMatchesEvent($rule, $event))
            ->values();
    }

    private function ruleMatchesEvent(object $rule, NetworkFaultEvent $event): bool
    {
        if ($event->status === 'resolved' && ! (bool) $rule->notify_resolved) {
            return false;
        }

        if ($this->severityRank($event->severity) < $this->severityRank($rule->min_severity)) {
            return false;
        }

        $scopes = collect($rule->scopes_json ?: self::SCOPES)->filter()->values();

        return $scopes->isEmpty() || $scopes->contains($event->suspected_scope ?: 'unknown');
    }

    private function evaluateRule(NetworkFaultEvent $event, object $rule, string $deliveryType): Collection
    {
        return collect($rule->channels_json ?: ['in_app'])
            ->filter(fn ($channel) => in_array($channel, self::CHANNELS, true))
            ->map(fn (string $channel) => $this->deliverForChannel($event, $rule, $deliveryType, $channel))
            ->filter()
            ->values();
    }

    private function deliverForChannel(NetworkFaultEvent $event, object $rule, string $deliveryType, string $channel): ?FaultAlertDelivery
    {
        $cooldown = max(0, (int) ($rule->cooldown_minutes ?? 30));
        $recentSent = $this->recentDelivery($event, $rule, $deliveryType, $channel, 'sent', $cooldown);

        if ($recentSent) {
            return $this->suppressedDelivery($event, $rule, $deliveryType, $channel, 'cooldown_active');
        }

        $message = $this->messageFor($event, $deliveryType);
        $title = $deliveryType === 'fault_resolved'
            ? 'Fault appears resolved: ' . $event->title
            : $event->title;
        $recipient = $this->recipientFor($rule, $channel);
        $metadata = $this->metadataFor($event, $deliveryType);

        $delivery = FaultAlertDelivery::create([
            'account_id' => $event->account_id,
            'site_id' => $event->site_id,
            'mikrotik_device_id' => $event->mikrotik_device_id,
            'network_fault_event_id' => $event->id,
            'fault_notification_rule_id' => $rule->id,
            'delivery_type' => $deliveryType,
            'status' => in_array($channel, ['in_app', 'log'], true) ? 'sent' : 'pending',
            'channel' => $channel,
            'severity' => $event->severity,
            'title' => $this->safeText($title),
            'message' => $message,
            'recipient' => $recipient,
            'sent_at' => in_array($channel, ['in_app', 'log'], true) ? now() : null,
            'metadata_json' => $metadata,
        ]);

        if ($channel === 'in_app') {
            $alert = $this->alerts->createAlert(
                $event->account_id,
                $event->site_id,
                $deliveryType === 'fault_resolved' ? 'network_fault_resolved' : 'network_fault_event',
                $this->eventSeverity($event->severity),
                $delivery->title,
                $delivery->message ?: $delivery->title,
                $event->mikrotik_device_id,
                'NetworkFaultEvent',
                $event->id
            );

            $delivery->update(['event_id' => $alert->id]);
        }

        if ($rule->id !== null && $delivery->status === 'sent') {
            FaultNotificationRule::whereKey($rule->id)->update(['last_triggered_at' => now()]);
        }

        return $delivery->fresh(['event']);
    }

    private function recentDelivery(NetworkFaultEvent $event, object $rule, string $deliveryType, string $channel, string $status, int $cooldownMinutes): ?FaultAlertDelivery
    {
        if ($cooldownMinutes <= 0) {
            return null;
        }

        return FaultAlertDelivery::query()
            ->where('network_fault_event_id', $event->id)
            ->when($rule->id === null, fn ($query) => $query->whereNull('fault_notification_rule_id'), fn ($query) => $query->where('fault_notification_rule_id', $rule->id))
            ->where('delivery_type', $deliveryType)
            ->where('channel', $channel)
            ->where('status', $status)
            ->where('sent_at', '>=', now()->subMinutes($cooldownMinutes))
            ->latest('sent_at')
            ->first();
    }

    private function suppressedDelivery(NetworkFaultEvent $event, object $rule, string $deliveryType, string $channel, string $reason): ?FaultAlertDelivery
    {
        $recentSuppressed = FaultAlertDelivery::query()
            ->where('network_fault_event_id', $event->id)
            ->when($rule->id === null, fn ($query) => $query->whereNull('fault_notification_rule_id'), fn ($query) => $query->where('fault_notification_rule_id', $rule->id))
            ->where('delivery_type', $deliveryType)
            ->where('channel', $channel)
            ->where('status', 'suppressed')
            ->where('created_at', '>=', now()->subMinutes(max(1, (int) ($rule->cooldown_minutes ?? 30))))
            ->latest()
            ->first();

        if ($recentSuppressed) {
            return $recentSuppressed;
        }

        return FaultAlertDelivery::create([
            'account_id' => $event->account_id,
            'site_id' => $event->site_id,
            'mikrotik_device_id' => $event->mikrotik_device_id,
            'network_fault_event_id' => $event->id,
            'fault_notification_rule_id' => $rule->id,
            'delivery_type' => $deliveryType,
            'status' => 'suppressed',
            'channel' => $channel,
            'severity' => $event->severity,
            'title' => $this->safeText($event->title),
            'message' => $this->messageFor($event, $deliveryType),
            'recipient' => $this->recipientFor($rule, $channel),
            'suppression_reason' => $reason,
            'metadata_json' => $this->metadataFor($event, $deliveryType),
        ]);
    }

    private function messageFor(NetworkFaultEvent $event, string $deliveryType): string
    {
        $prefix = $deliveryType === 'fault_resolved'
            ? 'Fault appears resolved: '
            : '';
        $parts = array_filter([
            $prefix . $event->summary,
            $event->recommendation,
        ]);

        return $this->safeText(implode(' ', $parts)) ?: $this->safeText($event->title);
    }

    private function metadataFor(NetworkFaultEvent $event, string $deliveryType): array
    {
        return [
            'delivery_type' => $deliveryType,
            'fault_type' => $event->fault_type,
            'suspected_scope' => $event->suspected_scope,
            'suspected_interface' => $event->suspected_interface,
            'affected_observation_count' => $event->affected_observation_count,
            'source_type' => $event->source_type,
            'source_id' => $event->source_id,
        ];
    }

    private function recipientFor(object $rule, string $channel): string
    {
        $recipients = collect($rule->recipients_json ?: [])->filter()->values();

        if ($recipients->isNotEmpty()) {
            return (string) $recipients->first();
        }

        return match ($channel) {
            'in_app' => 'account in-app alert center',
            'log' => 'local application log placeholder',
            'email_placeholder' => 'email placeholder',
            'sms_placeholder' => 'sms placeholder',
            'webhook_placeholder' => 'webhook placeholder',
            default => $channel,
        };
    }

    private function severityRank(?string $severity): int
    {
        return match ($severity) {
            'critical' => 50,
            'high' => 40,
            'medium', 'warning' => 30,
            'low' => 20,
            'info' => 10,
            default => 0,
        };
    }

    private function eventSeverity(string $severity): string
    {
        return match ($severity) {
            'critical' => 'critical',
            'high', 'medium' => 'warning',
            default => 'info',
        };
    }

    private function safeText(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = preg_replace('/(password|token|secret)\s*[=:]\s*\S+/i', '$1=[redacted]', $text) ?? $text;

        return Str::limit($text, 1000, '');
    }
}
