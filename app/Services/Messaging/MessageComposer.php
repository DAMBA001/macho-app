<?php

namespace App\Services\Messaging;

use App\Contracts\AuditLogger;
use App\Contracts\Messenger;
use App\Data\OutboundMessage;
use App\Enums\MessageChannel;
use App\Enums\MessageEvent;
use App\Models\Account;
use App\Models\Message;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Prepares and queues messages that staff compose for chosen subscribers. */
class MessageComposer
{
    public const PREFIX = 'compose:';

    public const KINDS = [MessageEvent::Manual, MessageEvent::Credentials, MessageEvent::PaymentInstructions];

    private ?Account $account = null;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Messenger $messenger,
        private readonly MessageTemplates $templates,
        private readonly TemplateRenderer $renderer,
        private readonly SmsRecipient $recipients,
        private readonly SmsProvider $provider,
        private readonly AuditLogger $audit,
    ) {}

    public function maxRecipients(): int
    {
        return max(1, (int) config('messaging.compose.max_recipients', 200));
    }

    /**
     * Load the chosen subscribers of the active account.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Subscriber>
     */
    public function subscribers(array $ids): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $max = $this->maxRecipients();

        if ($ids === []) {
            throw ValidationException::withMessages(['subscriber_ids' => 'Select at least one subscriber.']);
        }

        if (count($ids) > $max) {
            throw ValidationException::withMessages(['subscriber_ids' => "Select up to {$max} subscribers at a time."]);
        }

        $subscribers = $this->load($ids);

        if ($subscribers->count() !== count($ids)) {
            throw ValidationException::withMessages(['subscriber_ids' => 'One or more selected subscribers could not be found.']);
        }

        return $subscribers;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Subscriber>
     */
    public function load(array $ids): Collection
    {
        return Subscriber::query()
            ->where('account_id', $this->tenant->require())
            ->whereKey($ids)
            ->with('package')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    public function recipient(Subscriber $subscriber): ?string
    {
        if ($this->account === null || (int) $this->account->getKey() !== $this->tenant->require()) {
            $this->account = $this->tenant->account();
        }

        return $this->recipients->normalize($subscriber->phone, $this->account);
    }

    /**
     * Check a draft and work out who receives it and how large it is.
     *
     * @param  Collection<int, Subscriber>  $subscribers
     * @return array{kind: MessageEvent, recipients: Collection<int, Subscriber>, skipped: Collection<int, Subscriber>, body: string, preview: string, segments: int, total_segments: int}
     */
    public function review(MessageEvent $kind, Collection $subscribers, ?string $body): array
    {
        $status = $this->provider->status();

        if ($status['provider'] === null) {
            throw ValidationException::withMessages(['body' => (string) $status['reason']]);
        }

        [$recipients, $skipped] = $subscribers->partition(fn (Subscriber $subscriber) => $this->recipient($subscriber) !== null);
        $recipients = $recipients->values();
        $skipped = $skipped->values();

        if ($kind === MessageEvent::Manual) {
            $body = $this->renderer->text((string) $body);
            $max = (int) config('messaging.max_body_length');

            if ($body === '' || mb_strlen($body) > $max) {
                throw ValidationException::withMessages(['body' => "Enter a message of up to {$max} characters."]);
            }

            $preview = $body;
        } else {
            if ($subscribers->count() !== 1) {
                throw ValidationException::withMessages(['subscriber_ids' => 'Select exactly one subscriber for this message.']);
            }

            [$body, $preview] = $this->template($kind, $subscribers->first());
        }

        if ($recipients->isEmpty()) {
            throw ValidationException::withMessages(['subscriber_ids' => $subscribers->count() === 1
                ? 'This subscriber has no usable phone number.'
                : 'None of the selected subscribers has a usable phone number.']);
        }

        $segments = SmsMessenger::segments($body);

        return [
            'kind' => $kind,
            'recipients' => $recipients,
            'skipped' => $skipped,
            'body' => $body,
            'preview' => $preview,
            'segments' => $segments,
            'total_segments' => $segments * $recipients->count(),
        ];
    }

    /**
     * Queue one message per recipient. Repeating a send with the same key queues nothing new.
     *
     * @param  list<int>  $ids
     * @return array{sent: int, duplicate: bool}
     */
    public function send(string $key, MessageEvent $kind, array $ids, ?string $body): array
    {
        $accountId = $this->tenant->require();
        $prefix = self::PREFIX.$key.':';

        return DB::transaction(function () use ($accountId, $prefix, $key, $kind, $ids, $body): array {
            Account::query()->lockForUpdate()->findOrFail($accountId);

            $existing = Message::query()
                ->where('account_id', $accountId)
                ->where('dedupe_key', 'like', $prefix.'%')
                ->count();

            if ($existing > 0) {
                return ['sent' => $existing, 'duplicate' => true];
            }

            $review = $this->review($kind, $this->load($ids), $body);
            $sent = 0;

            foreach ($review['recipients'] as $subscriber) {
                $dedupe = $prefix.$subscriber->getKey();

                $message = $kind === MessageEvent::Manual
                    ? $this->messenger->send(new OutboundMessage(
                        channel: MessageChannel::Sms,
                        recipient: (string) $this->recipient($subscriber),
                        body: $review['body'],
                        subscriber: $subscriber,
                        event: MessageEvent::Manual,
                        dedupeKey: $dedupe,
                    ))
                    : $this->messenger->notify($subscriber, $kind, [], $dedupe);

                if ($message === null) {
                    throw ValidationException::withMessages(['body' => 'This message could not be sent.']);
                }

                $sent++;
            }

            $subject = $kind === MessageEvent::Manual ? null : $review['recipients']->first();

            $this->audit->record('messaging.'.$kind->value.'.sent', $subject, [], [
                'recipients' => $sent,
                'skipped' => $review['skipped']->count(),
                'segments' => $review['segments'],
            ], ['send' => $key]);

            return ['sent' => $sent, 'duplicate' => false];
        });
    }

    public function alreadySent(string $key): int
    {
        return Message::query()
            ->where('account_id', $this->tenant->require())
            ->where('dedupe_key', 'like', self::PREFIX.$key.':%')
            ->count();
    }

    /** @return array{0: string, 1: string} */
    private function template(MessageEvent $kind, Subscriber $subscriber): array
    {
        $label = (string) config("messaging.templates.{$kind->value}.label");
        $template = $this->templates->for($kind);

        if ($template === null || ! $template->is_enabled) {
            throw ValidationException::withMessages(['kind' => "The {$label} template is switched off."]);
        }

        $account = $this->tenant->account();
        $values = $this->templates->values($subscriber, $account);

        if ($kind === MessageEvent::Credentials) {
            $password = (string) $subscriber->access_password;

            if ($password === '') {
                throw ValidationException::withMessages(['kind' => 'This subscriber has no stored password.']);
            }

            $body = $this->renderer->render($template->body, $values + ['password' => $password], ['password']);
            $preview = $this->renderer->render($template->body, $values + ['password' => '********']);

            if (mb_strlen($body) > (int) config('messaging.max_body_length')) {
                throw ValidationException::withMessages(['kind' => "The {$label} message is too long to send."]);
            }
        } else {
            if ($subscriber->package === null && in_array('amount', $this->renderer->placeholders($template->body), true)) {
                throw ValidationException::withMessages(['kind' => 'This subscriber has no package to price.']);
            }

            $body = $this->renderer->render($template->body, $values + ['amount' => $subscriber->package?->price()->format()]);
            $body = Str::limit($body, (int) config('messaging.max_body_length'), '');
            $preview = $body;
        }

        if ($body === '') {
            throw ValidationException::withMessages(['kind' => "The {$label} template produced an empty message."]);
        }

        return [$body, $preview];
    }
}
