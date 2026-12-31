<?php

namespace Tests\Feature\Developer;

use App\Enums\ServiceExtensionReason;
use App\Events\PaymentConfirmed;
use App\Events\PaymentReversed;
use App\Events\SubscriberCreated;
use App\Events\SubscriberExpired;
use App\Events\SubscriberRenewed;
use App\Jobs\Developer\DeliverWebhook;
use App\Jobs\Developer\PruneWebhookDeliveries;
use App\Models\Payment;
use App\Models\ServiceExtension;
use App\Models\Subscriber;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Developer\WebhookEvents;
use App\Services\Developer\WebhookUrls;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use CreatesDeveloper, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeveloper();
    }

    private function delivery(Webhook $webhook, array $attributes = []): WebhookDelivery
    {
        $id = (string) Str::uuid();

        return WebhookDelivery::query()->create($attributes + [
            'webhook_id' => $webhook->id,
            'event_id' => $id,
            'event' => WebhookEvents::PAYMENT_CONFIRMED,
            'payload' => ['id' => $id, 'event' => WebhookEvents::PAYMENT_CONFIRMED, 'data' => ['id' => 1]],
        ]);
    }

    private function runJob(WebhookDelivery $delivery, int $attempt = 1): DeliverWebhook
    {
        $job = (new DeliverWebhook($this->account->id, $delivery->id))->withFakeQueueInteractions();
        $job->job->attempts = $attempt;
        app()->call([$job, 'handle']);

        return $job;
    }

    public function test_staff_manage_a_webhook_and_see_its_secret_once(): void
    {
        Http::fake(['*' => Http::response('', 204)]);

        $this->actingAs($this->owner)->get(route('developer.webhooks.create'))->assertOk()->assertSee('Payment confirmed');

        $this->post(route('developer.webhooks.store'), [
            'name' => 'CRM',
            'url' => 'https://Hooks.Example.com/macho',
            'events' => [WebhookEvents::PAYMENT_CONFIRMED],
        ])->assertRedirect();

        $webhook = Webhook::query()->sole();
        $this->assertSame('https://hooks.example.com/macho', $webhook->url);
        $secret = $webhook->secret;
        $this->assertStringStartsWith('whsec_', $secret);
        $this->assertNotSame($secret, DB::table('webhooks')->value('secret'));

        $this->get(route('developer.webhooks.show', $webhook))->assertOk()->assertSee($secret);
        $this->get(route('developer.webhooks.show', $webhook))->assertOk()->assertDontSee($secret);

        $this->get(route('developer.webhooks.edit', $webhook))->assertOk();
        $this->put(route('developer.webhooks.update', $webhook), [
            'name' => 'CRM sync',
            'url' => 'https://hooks.example.com/v2',
            'events' => [WebhookEvents::SUBSCRIBER_CREATED],
        ])->assertRedirect(route('developer.webhooks.show', $webhook));
        $this->assertSame([WebhookEvents::SUBSCRIBER_CREATED], $webhook->fresh()->events);

        $this->post(route('developer.webhooks.test', $webhook))->assertRedirect();
        $delivery = WebhookDelivery::query()->sole();
        $this->assertSame(WebhookEvents::TEST, $delivery->event);
        $this->assertSame(WebhookDelivery::DELIVERED, $delivery->status);
        $this->get(route('developer.index'))->assertOk()->assertSee('Test event')->assertSee('Delivered')->assertSee('HTTP 204');

        $this->post(route('developer.webhooks.pause', $webhook))->assertRedirect();
        $this->assertFalse($webhook->fresh()->is_active);
        $this->post(route('developer.webhooks.test', $webhook))->assertSessionHasErrors('webhook');
        $this->post(route('developer.webhooks.resume', $webhook))->assertRedirect();
        $this->assertTrue($webhook->fresh()->is_active);

        $this->post(route('developer.webhooks.rotate', $webhook))->assertRedirect();
        $rotated = $webhook->fresh()->secret;
        $this->assertNotSame($secret, $rotated);
        $this->get(route('developer.webhooks.show', $webhook))->assertSee($rotated);

        $this->delete(route('developer.webhooks.destroy', $webhook))->assertRedirect(route('developer.index'));
        $this->assertSame(0, Webhook::query()->count());
        $this->assertSame(0, WebhookDelivery::query()->count());

        foreach (['created', 'updated', 'tested', 'paused', 'resumed', 'secret_rotated', 'deleted'] as $action) {
            $this->assertSame(1, $this->audited("webhook.{$action}"), $action);
        }
    }

    public function test_sensitive_webhook_changes_need_a_confirmed_password(): void
    {
        $webhook = $this->webhook();
        $this->actingAs($this->owner)->withoutPasswordConfirmation();

        $this->post(route('developer.webhooks.store'), [])->assertRedirect(route('password.confirm'));
        $this->put(route('developer.webhooks.update', $webhook), [])->assertRedirect(route('password.confirm'));
        $this->post(route('developer.webhooks.rotate', $webhook))->assertRedirect(route('password.confirm'));
        $this->post(route('developer.webhooks.resume', $webhook))->assertRedirect(route('password.confirm'));
        $this->delete(route('developer.webhooks.destroy', $webhook))->assertRedirect(route('password.confirm'));
    }

    public function test_only_public_https_urls_are_accepted(): void
    {
        $this->resolver->hosts['private.example.com'] = ['10.0.0.5'];
        $this->resolver->hosts['mixed.example.com'] = ['93.184.216.34', '127.0.0.1'];
        $this->resolver->hosts['missing.example.com'] = [];

        $this->actingAs($this->owner);

        foreach ([
            'http://hooks.example.com/x',
            'ftp://hooks.example.com/x',
            'https://localhost/x',
            'https://router.local/x',
            'https://127.0.0.1/x',
            'https://169.254.169.254/latest',
            'https://[::1]/x',
            'https://[::ffff:127.0.0.1]/x',
            'https://2130706433/x',
            'https://user:pass@hooks.example.com/x',
            'https://hooks.example.com:22/x',
            'https://private.example.com/x',
            'https://mixed.example.com/x',
            'https://missing.example.com/x',
        ] as $url) {
            $this->post(route('developer.webhooks.store'), [
                'name' => 'Bad',
                'url' => $url,
                'events' => [WebhookEvents::PAYMENT_CONFIRMED],
            ])->assertSessionHasErrors('url');
        }

        $this->assertSame(0, Webhook::query()->count());

        $this->assertTrue(WebhookUrls::isPublic('8.8.8.8'));
        $this->assertTrue(WebhookUrls::isPublic('2606:4700:4700::1111'));
        foreach (['100.64.0.1', '192.168.1.1', '0.0.0.0', 'fd00::1', 'fe80::1', '64:ff9b::7f00:1', '2002:7f00:1::1'] as $address) {
            $this->assertFalse(WebhookUrls::isPublic($address), $address);
        }
    }

    public function test_billing_events_queue_signed_deliveries_without_secrets(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $webhook = $this->webhook();
        $this->webhook(['name' => 'Paused', 'is_active' => false]);
        $other = $this->makeAccount('Rival');
        $this->webhook(['name' => 'Rival'], $other);

        $subscriber = Subscriber::factory()->expired()->create(['access_password' => 'hidden-pass']);
        $payment = Payment::factory()->confirmed()->create([
            'subscriber_id' => $subscriber->id,
            'metadata' => ['note' => 'internal-metadata'],
        ]);
        $extension = ServiceExtension::query()->create([
            'subscriber_id' => $subscriber->id,
            'reason' => ServiceExtensionReason::Manual,
            'previous_expires_at' => now()->subDay(),
            'new_expires_at' => now()->addMonth(),
            'note' => 'internal-note',
        ]);

        // Events may be raised while another tenant is active.
        app(TenantContext::class)->set($other);

        PaymentConfirmed::dispatch($payment);
        PaymentConfirmed::dispatch($payment);
        PaymentReversed::dispatch($payment);
        SubscriberCreated::dispatch($subscriber);
        SubscriberRenewed::dispatch($subscriber, $extension);
        SubscriberExpired::dispatch($subscriber);

        app(TenantContext::class)->set($this->account);

        $deliveries = WebhookDelivery::query()->orderBy('id')->get();
        $this->assertSame(WebhookEvents::names(), $deliveries->pluck('event')->all());
        $this->assertSame([$webhook->id], $deliveries->pluck('webhook_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
        $this->assertSame(0, $this->as($other, fn () => WebhookDelivery::query()->count()));

        foreach ($deliveries as $delivery) {
            $this->assertSame(WebhookDelivery::DELIVERED, $delivery->status);
            $this->assertSame(1, $delivery->attempts);
            $this->assertSame(200, $delivery->response_status);
            $this->assertNotNull($delivery->delivered_at);

            $payload = json_encode($delivery->payload);
            foreach (['hidden-pass', 'access_password', 'internal-metadata', 'internal-note'] as $secret) {
                $this->assertStringNotContainsString($secret, $payload);
            }
        }

        $this->assertSame($extension->id, $deliveries[3]->payload['data']['extension']['id']);

        Http::assertSentCount(5);
        Http::assertSent(function (Request $request) {
            $timestamp = $request->header('X-Macho-Timestamp')[0];
            $expected = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$request->body(), 'whsec_test');

            return $request->url() === 'https://hooks.example.com/macho'
                && hash_equals($expected, $request->header('X-Macho-Signature')[0])
                && $request['id'] === $request->header('X-Macho-Event-Id')[0];
        });
    }

    public function test_only_subscribed_events_are_queued_on_the_default_queue(): void
    {
        Queue::fake();
        $this->webhook(['events' => [WebhookEvents::SUBSCRIBER_CREATED]]);
        $subscriber = Subscriber::factory()->create();

        PaymentConfirmed::dispatch(Payment::factory()->confirmed()->create());
        Queue::assertNothingPushed();

        SubscriberCreated::dispatch($subscriber);
        Queue::assertPushedOn('default', DeliverWebhook::class);
        $this->assertSame(WebhookDelivery::PENDING, WebhookDelivery::query()->sole()->status);
    }

    public function test_failed_deliveries_are_retried_until_attempts_run_out(): void
    {
        config(['developer.webhooks.attempts' => 3, 'developer.webhooks.backoff' => [30, 120]]);
        Http::fake(['*' => Http::response('nope', 500)]);
        $delivery = $this->delivery($this->webhook());

        $this->runJob($delivery)->assertReleased(30);
        $delivery->refresh();
        $this->assertSame(WebhookDelivery::RETRYING, $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertSame(500, $delivery->response_status);

        $this->runJob($delivery, 2)->assertReleased(120);
        $this->runJob($delivery, 3)->assertNotReleased();

        $delivery->refresh();
        $this->assertSame(WebhookDelivery::FAILED, $delivery->status);
        $this->assertSame(3, $delivery->attempts);

        $this->actingAs($this->owner)->get(route('developer.index'))->assertSee('Failed')->assertSee('HTTP 500');
    }

    public function test_a_retry_can_succeed(): void
    {
        Http::fake(['*' => Http::sequence()->push('', 503)->push('', 200)]);
        $delivery = $this->delivery($this->webhook());

        $this->runJob($delivery)->assertReleased();
        $this->runJob($delivery, 2)->assertNotReleased();

        $delivery->refresh();
        $this->assertSame(WebhookDelivery::DELIVERED, $delivery->status);
        $this->assertSame(2, $delivery->attempts);
        $this->assertNull($delivery->error);
    }

    public function test_the_address_is_checked_again_before_delivery(): void
    {
        Http::fake();
        $delivery = $this->delivery($this->webhook());
        $this->resolver->hosts['hooks.example.com'] = ['192.168.0.10'];

        $this->runJob($delivery)->assertNotReleased();

        Http::assertNothingSent();
        $delivery->refresh();
        $this->assertSame(WebhookDelivery::FAILED, $delivery->status);
        $this->assertStringContainsString('public internet address', $delivery->error);
    }

    public function test_redirects_are_not_followed_and_the_address_is_pinned(): void
    {
        $options = [];
        Http::fake(function (Request $request, array $given) use (&$options) {
            $options = $given;

            return Http::response('', 302, ['Location' => 'https://169.254.169.254/']);
        });
        $delivery = $this->delivery($this->webhook());

        $this->runJob($delivery)->assertNotReleased();

        Http::assertSentCount(1);
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame('', $options['proxy']);
        $this->assertSame(['hooks.example.com:443:93.184.216.34'], $options['curl'][CURLOPT_RESOLVE]);
        $this->assertSame(WebhookDelivery::FAILED, $delivery->fresh()->status);
        $this->assertSame(302, $delivery->fresh()->response_status);
    }

    public function test_connection_failures_are_recorded(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        $delivery = $this->delivery($this->webhook());

        $this->runJob($delivery)->assertReleased();

        $delivery->refresh();
        $this->assertSame(WebhookDelivery::RETRYING, $delivery->status);
        $this->assertNull($delivery->response_status);
    }

    public function test_pausing_cancels_waiting_deliveries(): void
    {
        Http::fake();
        $webhook = $this->webhook();
        $delivery = $this->delivery($webhook);

        $this->actingAs($this->owner)->post(route('developer.webhooks.pause', $webhook));
        $this->runJob($delivery);

        Http::assertNothingSent();
        $this->assertSame(WebhookDelivery::CANCELLED, $delivery->fresh()->status);
    }

    public function test_webhooks_from_another_account_are_hidden(): void
    {
        $other = $this->makeAccount('Rival');
        $foreign = $this->webhook(['name' => 'Rival hook'], $other);
        $this->as($other, fn () => $this->delivery($foreign));

        $this->actingAs($this->owner)->get(route('developer.index'))->assertOk()
            ->assertDontSee('Rival hook')->assertSee('No deliveries yet');

        $this->get(route('developer.webhooks.show', $foreign->id))->assertNotFound();
        $this->post(route('developer.webhooks.pause', $foreign->id))->assertNotFound();
        $this->delete(route('developer.webhooks.destroy', $foreign->id))->assertNotFound();
    }

    public function test_old_deliveries_are_pruned(): void
    {
        $webhook = $this->webhook();
        $old = $this->delivery($webhook, ['status' => WebhookDelivery::DELIVERED]);
        WebhookDelivery::query()->whereKey($old->id)->update(['created_at' => now()->subDays(40)]);
        $recent = $this->delivery($webhook);

        PruneWebhookDeliveries::dispatchAll(app(TenantContext::class));

        $this->assertSame([$recent->id], WebhookDelivery::query()->pluck('id')->all());
    }
}
