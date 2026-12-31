<?php

namespace Tests\Feature\Messaging;

use App\Contracts\MessageGateway;
use App\Contracts\Messenger;
use App\Data\DeliveryResult;
use App\Data\OutboundMessage;
use App\Enums\MessageChannel;
use App\Enums\MessageEvent;
use App\Enums\MessageStatus;
use App\Jobs\Messaging\SendMessage;
use App\Models\Account;
use App\Models\Integration;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Services\Messaging\AfricasTalkingGateway;
use App\Services\Messaging\SimulatorGateway;
use App\Services\Messaging\SmsProvider;
use App\Services\Messaging\TemplateRenderer;
use App\Tenancy\MissingTenantException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class MessengerTest extends TestCase
{
    use CreatesMessagingAccount, RefreshDatabase;

    private Account $account;

    private Messenger $messenger;

    protected function setUp(): void
    {
        parent::setUp();

        config(['messaging.africastalking.api_key' => null]);
        Http::preventStrayRequests();

        $this->account = $this->account();
        $this->useTenant($this->account);
        $this->messenger = app(Messenger::class);
    }

    public function test_gateways_are_registered(): void
    {
        $this->assertSame(AfricasTalkingGateway::class, config('billing.message_gateways.africastalking'));
        $this->assertSame(SimulatorGateway::class, config('billing.message_gateways.simulator'));
    }

    public function test_messages_are_queued_on_the_messaging_queue(): void
    {
        Queue::fake();

        $message = $this->messenger->send($this->sms());

        $this->assertSame(MessageStatus::Queued, $message->status);
        Queue::assertPushedOn('messaging', SendMessage::class, fn (SendMessage $job) => $job->accountId === $this->account->id && $job->messageId === $message->id);
    }

    public function test_messages_wait_for_the_transaction_to_commit(): void
    {
        DB::beginTransaction();
        $message = $this->messenger->send($this->sms());
        $this->assertSame(MessageStatus::Queued, $message->fresh()->status);
        DB::commit();

        $this->assertSame(MessageStatus::Delivered, $message->fresh()->status);
    }

    public function test_the_simulator_delivers_without_calling_out(): void
    {
        Http::fake();

        $message = $this->messenger->send($this->sms('0700 123 456'));

        $this->assertSame('+256700123456', $message->recipient);
        $this->assertSame(MessageStatus::Delivered, $message->status);
        $this->assertTrue($message->isSimulated());
        $this->assertNotNull($message->sent_at);
        $this->assertNotNull($message->delivered_at);
        Http::assertNothingSent();
    }

    public function test_a_repeated_dedupe_key_returns_the_existing_message(): void
    {
        Queue::fake();

        $first = $this->messenger->send($this->sms(dedupe: 'receipt:1'));
        $second = $this->messenger->send($this->sms(body: 'Changed', dedupe: 'receipt:1'));

        $this->assertSame($first->id, $second->id);
        $this->assertSame('Hello', $second->body);
        Queue::assertPushed(SendMessage::class, 1);

        $other = $this->account('Other');
        $this->useTenant($other);
        $this->assertNotSame($first->id, $this->messenger->send($this->sms(dedupe: 'receipt:1'))->id);
    }

    public function test_a_job_does_not_send_twice(): void
    {
        $this->africasTalking($this->account);
        $this->fakeAfricasTalking();

        $message = $this->messenger->send($this->sms());
        $this->useTenant(null);
        app()->call([new SendMessage($this->account->id, $message->id), 'handle']);

        Http::assertSentCount(1);
    }

    public function test_account_credentials_use_the_sandbox_adapter(): void
    {
        $integration = $this->africasTalking($this->account);
        $integration->update(['settings' => ['sender_id' => 'ACME']]);
        config(['messaging.africastalking.api_key' => 'environment-key']);
        $this->fakeAfricasTalking();

        $message = $this->messenger->send($this->sms());

        $this->assertSame(MessageStatus::Sent, $message->status);
        $this->assertSame('ATXid_1', $message->provider_reference);
        $this->assertSame(35, $message->cost_minor);
        $this->assertSame($integration->id, $message->integration_id);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.sandbox.africastalking.com/version1/messaging'
            && $request->hasHeader('apiKey', 'account-api-key')
            && $request['username'] === 'sandbox'
            && $request['to'] === '+256700123456'
            && $request['message'] === 'Hello'
            && $request['from'] === 'ACME');
    }

    public function test_environment_credentials_use_the_sandbox_adapter(): void
    {
        config(['messaging.africastalking.api_key' => 'environment-key']);
        $this->fakeAfricasTalking();

        $message = $this->messenger->send($this->sms());

        $this->assertSame(AfricasTalkingGateway::KEY, $message->integration->provider);
        Http::assertSent(fn (Request $request) => $request->hasHeader('apiKey', 'environment-key'));
    }

    public function test_provider_rejections_are_recorded(): void
    {
        $this->africasTalking($this->account);
        $this->fakeAfricasTalking('None', 403, 'InvalidPhoneNumber');

        $message = $this->messenger->send($this->sms());

        $this->assertSame(MessageStatus::Failed, $message->status);
        $this->assertStringContainsString('InvalidPhoneNumber', $message->error);
        $this->assertNull($message->sent_at);
    }

    public function test_http_failures_are_recorded_without_credentials(): void
    {
        $this->africasTalking($this->account);
        Http::fake(['*' => Http::response('account-api-key is invalid', 401)]);

        $message = $this->messenger->send($this->sms());

        $this->assertSame(MessageStatus::Failed, $message->status);
        $this->assertStringNotContainsString('account-api-key', $message->error);
    }

    public function test_the_simulator_is_refused_in_production(): void
    {
        $this->app['env'] = 'production';

        $message = $this->messenger->send($this->sms());
        $this->assertSame(MessageStatus::Failed, $message->status);
        $this->assertSame('No SMS provider is configured.', $message->error);
        $this->assertFalse(app(SmsProvider::class)->available());

        $this->expectException(RuntimeException::class);
        app(SimulatorGateway::class)->send(new Integration, $this->sms());
    }

    public function test_gateways_are_resolved_from_the_registry(): void
    {
        $gateway = new class implements MessageGateway
        {
            public function send(Integration $integration, OutboundMessage $message): DeliveryResult
            {
                return new DeliveryResult(MessageStatus::Sent, 'custom-1');
            }
        };
        config(['billing.message_gateways.simulator' => $gateway::class]);
        $this->app->instance($gateway::class, $gateway);

        $this->assertSame('custom-1', $this->messenger->send($this->sms())->provider_reference);
    }

    public function test_notify_renders_the_default_template(): void
    {
        $subscriber = $this->subscriber($this->account, ['name' => 'Jane', 'account_number' => 'SUB-000042']);

        $message = $this->messenger->notify($subscriber, MessageEvent::PaymentReceived, ['amount' => 'UGX 50,000'], 'p1');

        $this->assertSame('payment_received', $message->event);
        $this->assertSame($subscriber->id, $message->subscriber_id);
        $this->assertStringContainsString('Acme: Hi Jane, we received your payment of UGX 50,000.', $message->body);
        $this->assertStringContainsString('SUB-000042', $message->body);
        $this->assertSame($message->id, $this->messenger->notify($subscriber, MessageEvent::PaymentReceived, [], 'p1')->id);
    }

    public function test_notify_returns_null_when_off_or_unreachable(): void
    {
        $subscriber = $this->subscriber($this->account);
        MessageTemplate::query()->create(['event' => 'expired', 'body' => 'Bye', 'is_enabled' => false]);

        $this->assertNull($this->messenger->notify($subscriber, MessageEvent::Expired));
        $this->assertNull($this->messenger->notify($this->subscriber($this->account, ['phone' => null]), MessageEvent::ExpiryReminder));
        $this->assertNull($this->messenger->notify($subscriber, MessageEvent::Welcome));
        $this->assertSame(0, Message::query()->count());
    }

    public function test_notify_uses_archived_packages(): void
    {
        $subscriber = $this->subscriber($this->account);
        $name = $subscriber->package->name;
        $subscriber->package->delete();

        $message = $this->messenger->notify($subscriber->fresh(), MessageEvent::Expired);

        $this->assertStringContainsString($name, $message->body);
    }

    public function test_variables_are_rendered_as_plain_text(): void
    {
        $renderer = app(TemplateRenderer::class);

        $this->assertSame(
            'Hi Jane {{other}} & co',
            $renderer->render('Hi {{name}}', ['name' => "<b>Jane</b>\n{{other}} &amp; co", 'other' => 'nope']),
        );
        $this->assertSame('{{ 7*7 }}', $renderer->render('{{ 7*7 }}', []));
    }

    public function test_invalid_messages_are_rejected(): void
    {
        foreach ([
            $this->sms('abc'),
            $this->sms(body: '   '),
            new OutboundMessage(MessageChannel::Email, 'a@example.com', 'Hi'),
        ] as $message) {
            try {
                $this->messenger->send($message);
                $this->fail('The message should have been rejected.');
            } catch (ValidationException) {
                $this->assertSame(0, Message::query()->count());
            }
        }
    }

    public function test_subscribers_of_another_account_are_rejected(): void
    {
        $foreign = $this->subscriber($this->account('Other'));

        $this->expectException(ModelNotFoundException::class);
        $this->messenger->notify($foreign, MessageEvent::Expired);
    }

    public function test_sending_needs_a_tenant(): void
    {
        $this->useTenant(null);

        $this->expectException(MissingTenantException::class);
        $this->messenger->send($this->sms());
    }
}
