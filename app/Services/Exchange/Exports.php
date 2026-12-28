<?php

namespace App\Services\Exchange;

use App\Models\Account;
use App\Models\NetworkSession;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class Exports
{
    public function __construct(
        private readonly RecordFilters $filters,
        private readonly TenantContext $tenant,
    ) {}

    public function subscribers(array $filters): ExportDefinition
    {
        $timezone = RecordFilters::timezone($this->tenant->account());

        $query = $this->filters->subscribers($filters)
            ->select([
                'id', 'account_id', 'package_id', 'site_id', 'mikrotik_device_id', 'type', 'status', 'account_number',
                'username', 'name', 'phone', 'email', 'address', 'static_ip', 'mac_address', 'expires_at', 'grace_until',
                'paused_at', 'blocked_at', 'block_reason', 'data_used_bytes', 'last_online_at', 'created_at',
            ])
            ->with(['package:id,name,deleted_at', 'router:id,name', 'site:id,name']);

        return new ExportDefinition('subscribers', $query, $filters, [
            'id', 'account_number', 'name', 'username', 'type', 'status', 'phone', 'email', 'address',
            'package', 'router', 'site', 'static_ip', 'mac_address', 'expires_at', 'grace_until',
            'paused_at', 'blocked_at', 'block_reason', 'data_used_bytes', 'last_online_at', 'created_at',
        ], fn (Subscriber $subscriber) => [
            $subscriber->id,
            $subscriber->account_number,
            $subscriber->name,
            $subscriber->username,
            $subscriber->type?->value,
            $subscriber->status?->value,
            $subscriber->phone,
            $subscriber->email,
            $subscriber->address,
            $subscriber->package?->name,
            $subscriber->router?->name,
            $subscriber->site?->name,
            $subscriber->static_ip,
            $subscriber->mac_address,
            $this->time($subscriber->expires_at, $timezone),
            $this->time($subscriber->grace_until, $timezone),
            $this->time($subscriber->paused_at, $timezone),
            $this->time($subscriber->blocked_at, $timezone),
            $subscriber->block_reason,
            $subscriber->data_used_bytes,
            $this->time($subscriber->last_online_at, $timezone),
            $this->time($subscriber->created_at, $timezone),
        ], $timezone);
    }

    public function payments(array $filters): ExportDefinition
    {
        $account = $this->tenant->account();
        $timezone = RecordFilters::timezone($account);

        $query = $this->filters->payments($filters, $timezone)
            ->select([
                'id', 'account_id', 'subscriber_id', 'package_id', 'invoice_id', 'mikrotik_device_id', 'recorded_by',
                'reference', 'provider', 'provider_reference', 'receipt_number', 'method', 'purpose', 'channel', 'status',
                'amount_minor', 'currency', 'payer_phone', 'payer_reference', 'renews_service',
                'confirmed_at', 'applied_at', 'reversed_at', 'created_at',
            ])
            ->with([
                'subscriber:id,account_number,name,deleted_at',
                'package:id,name,deleted_at',
                'invoice:id,number',
                'router:id,name',
                'recorder' => fn ($user) => $user->select(['id', 'account_id', 'name'])->where('account_id', $account->id),
            ]);

        return new ExportDefinition('payments', $query, $filters, [
            'id', 'reference', 'receipt_number', 'created_at', 'status', 'amount', 'currency', 'method', 'purpose',
            'provider', 'provider_reference', 'subscriber_account_number', 'subscriber_name', 'package', 'invoice',
            'router', 'payer_phone', 'payer_reference', 'channel', 'renews_service', 'recorded_by',
            'confirmed_at', 'applied_at', 'reversed_at',
        ], fn (Payment $payment) => [
            $payment->id,
            $payment->reference,
            $payment->receipt_number,
            $this->time($payment->created_at, $timezone),
            $payment->status?->value,
            $payment->amount()->toDecimal(),
            $payment->currency,
            $payment->method?->value,
            $payment->purpose?->value,
            $payment->provider,
            // Manual payments keep an internal idempotency key here.
            $payment->isManual() ? null : $payment->provider_reference,
            $payment->subscriber?->account_number,
            $payment->subscriber?->name,
            $payment->package?->name,
            $payment->invoice?->number,
            $payment->router?->name,
            $payment->payer_phone,
            $payment->payer_reference,
            $payment->channel,
            $payment->renews_service ? 'yes' : 'no',
            $payment->recorder?->name,
            $this->time($payment->confirmed_at, $timezone),
            $this->time($payment->applied_at, $timezone),
            $this->time($payment->reversed_at, $timezone),
        ], $timezone);
    }

    public function sessions(array $filters): ExportDefinition
    {
        $timezone = RecordFilters::timezone($this->tenant->account());

        $query = $this->filters->sessions($filters, $timezone)
            ->select([
                'id', 'account_id', 'mikrotik_device_id', 'subscriber_id', 'acct_session_id', 'username', 'service_type',
                'framed_ip', 'mac_address', 'started_at', 'last_update_at', 'stopped_at', 'upload_bytes', 'download_bytes',
                'terminate_cause',
            ])
            ->with([
                'router:id,name',
                'subscriber' => fn ($subscriber) => $subscriber->withTrashed()
                    ->select(['id', 'package_id', 'type', 'account_number', 'name', 'deleted_at'])
                    ->with('package:id,name,deleted_at'),
            ]);

        return new ExportDefinition('sessions', $query, $filters, [
            'id', 'acct_session_id', 'subscriber_account_number', 'subscriber_name', 'username', 'type', 'package',
            'router', 'ip_address', 'mac_address', 'started_at', 'stopped_at', 'last_update_at', 'duration_seconds',
            'upload_bytes', 'download_bytes', 'total_bytes', 'terminate_cause',
        ], fn (NetworkSession $session) => [
            $session->id,
            $session->acct_session_id,
            $session->subscriber?->account_number,
            $session->subscriber?->name,
            $session->username,
            $session->subscriber?->type?->value ?? $session->service_type,
            $session->subscriber?->package?->name,
            $session->router?->name,
            $session->framed_ip,
            $session->mac_address,
            $this->time($session->started_at, $timezone),
            $this->time($session->stopped_at, $timezone),
            $this->time($session->last_update_at, $timezone),
            $this->duration($session),
            $session->upload_bytes,
            $session->download_bytes,
            $session->totalBytes(),
            $session->terminate_cause,
        ], $timezone);
    }

    /** @return array{from: string, to: string} */
    public function sessionRange(Account $account, ?string $from = null, ?string $to = null): array
    {
        $timezone = RecordFilters::timezone($account);
        $days = min($this->maxSessionDays(), max(1, (int) config('exchange.sessions.default_days', 30)));

        $end = $to !== null ? RecordFilters::day($to, $timezone) : CarbonImmutable::now($timezone)->startOfDay();
        $start = $from !== null ? RecordFilters::day($from, $timezone) : $end->subDays($days - 1);

        return ['from' => $start->toDateString(), 'to' => $end->toDateString()];
    }

    public function maxSessionDays(): int
    {
        return max(1, (int) config('exchange.sessions.max_days', 366));
    }

    private function duration(NetworkSession $session): int
    {
        $end = $session->stopped_at ?? $session->last_update_at;

        return max(0, $end->getTimestamp() - $session->started_at->getTimestamp());
    }

    private function time(?CarbonInterface $time, string $timezone): ?string
    {
        return $time?->copy()->setTimezone($timezone)->format('Y-m-d\TH:i:sP');
    }
}
