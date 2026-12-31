<?php

namespace App\Services\Vouchers;

use App\Contracts\AuditLogger;
use App\Contracts\Messenger;
use App\Data\OutboundMessage;
use App\Enums\MessageChannel;
use App\Enums\MessageEvent;
use App\Models\Message;
use App\Models\Voucher;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Sends voucher codes by SMS to any phone number. */
class VoucherSms
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Messenger $messenger,
        private readonly AuditLogger $audit,
    ) {}

    public function send(Voucher $voucher, string $phone, ?string $token = null, ?Message $resendOf = null): Message
    {
        $account = $this->tenant->account();
        $voucher = Voucher::query()->where('account_id', $account->id)->with('package')->findOrFail($voucher->getKey());

        if (! $voucher->isUsable()) {
            throw ValidationException::withMessages(['phone' => 'Only unused vouchers can be sent.']);
        }

        $key = $this->prefix($voucher).($token ?? (string) Str::uuid());
        $repeated = Message::query()->where('account_id', $account->id)->where('dedupe_key', $key)->exists();

        $timezone = $account->timezone ?: config('billing.defaults.timezone');
        $template = (string) config('vouchers.sms.body').($voucher->expires_at ? (string) config('vouchers.sms.expiry_suffix') : '');
        $body = strtr($template, [
            '{company}' => Str::limit($account->displayName(), 60, ''),
            '{package}' => Str::limit((string) $voucher->package?->name, 60, ''),
            '{code}' => $voucher->code,
            '{expires_at}' => (string) $voucher->expires_at?->setTimezone($timezone)->format('j M Y H:i'),
        ]);

        try {
            $message = $this->messenger->send(new OutboundMessage(
                channel: MessageChannel::Sms,
                recipient: $phone,
                body: $body,
                event: MessageEvent::VoucherIssued,
                dedupeKey: $key,
            ));
        } catch (ValidationException $e) {
            $reason = collect($e->errors())->flatten()->first();

            throw ValidationException::withMessages(['phone' => is_string($reason) ? $reason : 'The SMS could not be sent.']);
        }

        if (! $repeated) {
            $this->audit->record($resendOf ? 'voucher.sms_resent' : 'voucher.sms_sent', $voucher, [], [], array_filter([
                'message_id' => $message->id,
                'recipient' => $message->recipient,
                'resend_of' => $resendOf?->id,
            ]));
        }

        return $message;
    }

    public function resend(Voucher $voucher, int $messageId, ?string $token = null): Message
    {
        $previous = $this->history($voucher)->findOrFail($messageId);

        return $this->send($voucher, $previous->recipient, $token, $previous);
    }

    /** @return Collection<int, Message> */
    public function sent(Voucher $voucher, int $limit = 10): Collection
    {
        return $this->history($voucher)
            ->latest('id')
            ->limit($limit)
            ->get(['id', 'account_id', 'recipient', 'status', 'error', 'created_at', 'sent_at', 'delivered_at']);
    }

    private function history(Voucher $voucher): Builder
    {
        return Message::query()
            ->where('account_id', $this->tenant->require())
            ->where('event', MessageEvent::VoucherIssued->value)
            ->where('dedupe_key', 'like', $this->prefix($voucher).'%');
    }

    private function prefix(Voucher $voucher): string
    {
        return 'voucher-sms:'.$voucher->getKey().':';
    }
}
