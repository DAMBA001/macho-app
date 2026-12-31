<?php

namespace App\Services\Developer;

use App\Contracts\AuditLogger;
use App\Models\Account;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Webhooks
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
        private readonly WebhookUrls $urls,
        private readonly WebhookDispatcher $dispatcher,
    ) {}

    /**
     * @param  list<string>  $events
     * @return array{0: Webhook, 1: string}
     */
    public function create(string $name, string $url, array $events): array
    {
        $url = $this->validUrl($url);
        $events = $this->validEvents($events);
        $secret = self::secret();
        $accountId = $this->tenant->require();

        $webhook = DB::transaction(function () use ($accountId, $name, $url, $events, $secret): Webhook {
            Account::query()->whereKey($accountId)->lockForUpdate()->first();

            $limit = max(1, (int) config('developer.webhooks.max_webhooks'));

            if (Webhook::query()->count() >= $limit) {
                throw ValidationException::withMessages(['name' => "This workspace already has {$limit} webhooks. Delete one first."]);
            }

            $webhook = Webhook::query()->create([
                'name' => $name,
                'url' => $url,
                'secret' => $secret,
                'events' => $events,
                'is_active' => true,
            ]);

            $this->audit->record('webhook.created', $webhook, [], $this->snapshot($webhook));

            return $webhook;
        });

        return [$webhook, $secret];
    }

    /** @param  list<string>  $events */
    public function update(Webhook $webhook, string $name, string $url, array $events): Webhook
    {
        $url = $this->validUrl($url);
        $events = $this->validEvents($events);

        return DB::transaction(function () use ($webhook, $name, $url, $events): Webhook {
            $locked = $this->lock($webhook);
            $old = $this->snapshot($locked);
            $locked->fill(['name' => $name, 'url' => $url, 'events' => $events]);

            if ($locked->isDirty()) {
                $urlChanged = $locked->isDirty('url');
                $locked->save();
                $this->audit->record('webhook.updated', $locked, $old, $this->snapshot($locked), ['url_changed' => $urlChanged]);
            }

            return $locked;
        });
    }

    public function setActive(Webhook $webhook, bool $active): void
    {
        if ($active) {
            $this->validUrl($webhook->url);
        }

        DB::transaction(function () use ($webhook, $active): void {
            $locked = $this->lock($webhook);

            if ($locked->is_active === $active) {
                return;
            }

            $locked->update(['is_active' => $active]);

            if (! $active) {
                $locked->deliveries()
                    ->whereIn('status', [WebhookDelivery::PENDING, WebhookDelivery::RETRYING])
                    ->update(['status' => WebhookDelivery::CANCELLED, 'error' => 'The webhook was paused.', 'updated_at' => now()]);
            }

            $this->audit->record($active ? 'webhook.resumed' : 'webhook.paused', $locked, ['is_active' => ! $active], ['is_active' => $active]);
        });
    }

    public function rotateSecret(Webhook $webhook): string
    {
        $secret = self::secret();

        DB::transaction(function () use ($webhook, $secret): void {
            $locked = $this->lock($webhook);
            $locked->update(['secret' => $secret]);
            $this->audit->record('webhook.secret_rotated', $locked);
        });

        return $secret;
    }

    public function sendTest(Webhook $webhook): WebhookDelivery
    {
        if (! $webhook->is_active) {
            throw ValidationException::withMessages(['webhook' => 'Resume this webhook before sending a test event.']);
        }

        $delivery = $this->dispatcher->test($webhook);
        $this->audit->record('webhook.tested', $webhook, [], [], ['delivery_id' => $delivery->id]);

        return $delivery;
    }

    public function delete(Webhook $webhook): void
    {
        DB::transaction(function () use ($webhook): void {
            $locked = $this->lock($webhook);
            $this->audit->record('webhook.deleted', $locked, $this->snapshot($locked));
            $locked->deliveries()->delete();
            $locked->delete();
        });
    }

    private static function secret(): string
    {
        return 'whsec_'.Str::random(40);
    }

    private function lock(Webhook $webhook): Webhook
    {
        return Webhook::query()->whereKey($webhook->getKey())->lockForUpdate()->firstOrFail();
    }

    private function validUrl(string $url): string
    {
        try {
            return $this->urls->check($url)['url'];
        } catch (WebhookUrlException $exception) {
            throw ValidationException::withMessages(['url' => $exception->getMessage()]);
        }
    }

    /**
     * @param  list<string>  $events
     * @return list<string>
     */
    private function validEvents(array $events): array
    {
        $events = array_values(array_intersect(WebhookEvents::names(), $events));

        if ($events === []) {
            throw ValidationException::withMessages(['events' => 'Choose at least one event.']);
        }

        return $events;
    }

    /** @return array<string, mixed> */
    private function snapshot(Webhook $webhook): array
    {
        // Paths and query strings can carry receiver credentials, so only the host is logged.
        return [
            'name' => $webhook->name,
            'host' => $webhook->host(),
            'events' => $webhook->events,
            'is_active' => $webhook->is_active,
        ];
    }
}
