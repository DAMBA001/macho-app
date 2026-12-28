<?php

namespace App\Services\Messaging;

use App\Contracts\Messenger;
use App\Data\OutboundMessage;
use App\Enums\MessageChannel;
use App\Enums\MessageEvent;
use App\Enums\MessageStatus;
use App\Jobs\Messaging\SendMessage;
use App\Models\Message;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SmsMessenger implements Messenger
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly MessageTemplates $templates,
        private readonly TemplateRenderer $renderer,
        private readonly SmsRecipient $recipients,
    ) {}

    public function send(OutboundMessage $message): Message
    {
        $accountId = $this->tenant->require();

        if ($message->subscriber !== null) {
            $this->assertOwned($message->subscriber, $accountId);
        }

        $dedupeKey = $this->dedupeKey($message->dedupeKey);

        if ($dedupeKey !== null && ($existing = $this->existing($accountId, $dedupeKey)) !== null) {
            return $existing;
        }

        if ($message->channel !== MessageChannel::Sms) {
            throw ValidationException::withMessages(['channel' => 'Only SMS messages are supported.']);
        }

        $recipient = $this->recipients->normalize($message->recipient, $this->tenant->account());

        if ($recipient === null) {
            throw ValidationException::withMessages(['recipient' => 'Enter a valid phone number, for example +256700123456.']);
        }

        $body = $this->renderer->text($message->body);
        $max = (int) config('messaging.max_body_length');

        if ($body === '' || mb_strlen($body) > $max) {
            throw ValidationException::withMessages(['body' => "Enter a message of up to {$max} characters."]);
        }

        $user = Auth::guard('web')->user();

        try {
            $record = DB::transaction(fn () => Message::query()->create([
                'account_id' => $accountId,
                'subscriber_id' => $message->subscriber?->getKey(),
                'user_id' => $user !== null && (int) $user->getAttribute('account_id') === $accountId ? $user->getAuthIdentifier() : null,
                'channel' => MessageChannel::Sms,
                'event' => $message->event?->value,
                'recipient' => $recipient,
                'subject' => $message->subject === null ? null : Str::limit($message->subject, 255, ''),
                'body' => $body,
                'status' => MessageStatus::Queued,
                'dedupe_key' => $dedupeKey,
                'segments' => self::segments($body),
            ]));
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $dedupeKey === null ? null : $this->existing($accountId, $dedupeKey);

            return $existing ?? throw $exception;
        }

        SendMessage::dispatch($accountId, (int) $record->getKey());

        return $record->refresh();
    }

    public function notify(Subscriber $subscriber, MessageEvent $event, array $variables = [], ?string $dedupeKey = null): ?Message
    {
        $accountId = $this->tenant->require();
        $this->assertOwned($subscriber, $accountId);

        $template = $this->templates->for($event);

        if ($template === null || ! $template->is_enabled || $subscriber->trashed()) {
            return null;
        }

        unset($variables['password']);

        if ($event === MessageEvent::Credentials) {
            $subscriber = Subscriber::query()->where('account_id', $accountId)->find($subscriber->getKey());

            if ($subscriber === null || (string) $subscriber->access_password === '') {
                return null;
            }

            $variables['password'] = (string) $subscriber->access_password;
            $variables['username'] = $subscriber->username;
        }

        if ($event === MessageEvent::PaymentInstructions && ! isset($variables['amount'])) {
            $subscriber->loadMissing('package');
            $variables['amount'] = $subscriber->package?->price()->format();
        }

        $account = $this->tenant->account();
        $recipient = $this->recipients->normalize($subscriber->phone, $account);

        if ($recipient === null) {
            return null;
        }

        $body = $this->renderer->render($template->body, $this->templates->values($subscriber, $account, $variables), ['password']);

        if ($body === '') {
            return null;
        }

        if ($event === MessageEvent::Credentials && mb_strlen($body) > (int) config('messaging.max_body_length')) {
            return null;
        }

        return $this->send(new OutboundMessage(
            channel: MessageChannel::Sms,
            recipient: $recipient,
            body: Str::limit($body, (int) config('messaging.max_body_length'), ''),
            subject: $template->subject,
            subscriber: $subscriber,
            event: $event,
            dedupeKey: $dedupeKey,
        ));
    }

    public static function segments(string $body): int
    {
        $gsm = preg_match('/^[\n\r\x20-\x7E£¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ¤¡ÄÖÑÜ§¿äöñüà€]*$/u', $body) === 1;
        $length = mb_strlen($body);
        [$single, $multi] = $gsm ? [160, 153] : [70, 67];

        return $length <= $single ? 1 : (int) ceil($length / $multi);
    }

    private function existing(int $accountId, string $dedupeKey): ?Message
    {
        return Message::query()->where('account_id', $accountId)->where('dedupe_key', $dedupeKey)->first();
    }

    private function dedupeKey(?string $key): ?string
    {
        $key = trim((string) $key);

        if ($key === '') {
            return null;
        }

        return mb_strlen($key) > 128 ? 'sha256:'.hash('sha256', $key) : $key;
    }

    private function assertOwned(Subscriber $subscriber, int $accountId): void
    {
        if ((int) $subscriber->account_id !== $accountId) {
            throw (new ModelNotFoundException)->setModel(Subscriber::class, [$subscriber->getKey()]);
        }
    }
}
