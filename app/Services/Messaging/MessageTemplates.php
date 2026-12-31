<?php

namespace App\Services\Messaging;

use App\Contracts\AuditLogger;
use App\Enums\MessageChannel;
use App\Enums\MessageEvent;
use App\Models\Account;
use App\Models\MessageTemplate;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MessageTemplates
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
        private readonly TemplateRenderer $renderer,
    ) {}

    /** @return list<MessageEvent> */
    public function events(): array
    {
        return array_map(fn (string $event) => MessageEvent::from($event), array_keys(config('messaging.templates')));
    }

    public function supports(MessageEvent $event): bool
    {
        return array_key_exists($event->value, config('messaging.templates'));
    }

    /** The account's template, falling back to the default. Null when neither exists. */
    public function for(MessageEvent $event): ?MessageTemplate
    {
        $stored = MessageTemplate::query()
            ->where('account_id', $this->tenant->require())
            ->where('event', $event->value)
            ->where('channel', MessageChannel::Sms->value)
            ->first();

        if ($stored !== null) {
            return $stored;
        }

        if (! $this->supports($event)) {
            return null;
        }

        return new MessageTemplate([
            'account_id' => $this->tenant->require(),
            'event' => $event->value,
            'channel' => MessageChannel::Sms,
            'is_enabled' => true,
            'body' => config("messaging.templates.{$event->value}.body"),
        ]);
    }

    public function isEnabled(MessageEvent $event): bool
    {
        return (bool) $this->for($event)?->is_enabled;
    }

    /** @return list<string> */
    public function variables(MessageEvent $event): array
    {
        return array_values(array_unique(array_merge(
            config('messaging.common_variables'),
            config("messaging.templates.{$event->value}.variables", []),
        )));
    }

    public function save(MessageEvent $event, string $body, bool $enabled): MessageTemplate
    {
        $accountId = $this->tenant->require();
        $body = $this->renderer->text($body);
        $max = (int) config('messaging.max_body_length');

        if ($body === '' || mb_strlen($body) > $max) {
            throw ValidationException::withMessages(['body' => "Enter a message of up to {$max} characters."]);
        }

        $unknown = array_diff($this->renderer->placeholders($body), $this->variables($event));

        if ($unknown !== []) {
            throw ValidationException::withMessages(['body' => 'Unknown variable: '.implode(', ', $unknown).'.']);
        }

        return DB::transaction(function () use ($accountId, $event, $body, $enabled): MessageTemplate {
            Account::query()->lockForUpdate()->findOrFail($accountId);

            $template = $this->for($event) ?? throw ValidationException::withMessages(['body' => 'This template is not supported.']);
            $old = ['body' => $template->body, 'is_enabled' => (bool) $template->is_enabled];
            $new = ['body' => $body, 'is_enabled' => $enabled];

            if ($old === $new) {
                return $template;
            }

            $template->fill($new)->save();
            $this->audit->record('messaging.template.updated', $template, $old, $new, ['event' => $event->value]);

            return $template;
        });
    }

    /**
     * @param  array<string, scalar|null>  $variables
     * @return array<string, scalar|null>
     */
    public function values(Subscriber $subscriber, Account $account, array $variables = []): array
    {
        $subscriber->loadMissing('package');

        return array_merge([
            'company' => $account->displayName(),
            'name' => $subscriber->name,
            'account_number' => $subscriber->account_number,
            'username' => $subscriber->username,
            'package' => $subscriber->package?->name ?? 'internet',
            'expires_at' => $this->time($subscriber->expires_at, $account),
            'support_phone' => $account->support_phone ?? $account->phone,
        ], $variables);
    }

    public function time(?CarbonInterface $time, Account $account): string
    {
        if ($time === null) {
            return 'further notice';
        }

        $timezone = $account->timezone ?: config('billing.defaults.timezone');

        return $time->copy()->setTimezone($timezone)->format('j M Y H:i');
    }
}
