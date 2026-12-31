<?php

namespace Tests\Feature\Messaging;

use App\Contracts\Messenger;
use App\Enums\IntegrationKind;
use App\Enums\MessageStatus;
use App\Models\Account;
use App\Models\Integration;
use App\Models\Message;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeliveryReportTest extends TestCase
{
    use CreatesMessagingAccount, RefreshDatabase;

    private Account $account;

    private Integration $integration;

    protected function setUp(): void
    {
        parent::setUp();

        config(['messaging.africastalking.api_key' => null]);
        $this->account = $this->account();
        $this->integration = $this->africasTalking($this->account);
    }

    private function sent(Account $account): Message
    {
        return app(TenantContext::class)->runAs($account, fn () => app(Messenger::class)->send($this->sms()));
    }

    private function reload(Message $message): Message
    {
        return app(TenantContext::class)->runAs((int) $message->account_id, fn () => Message::query()->findOrFail($message->id));
    }

    private function url(?Integration $integration = null): string
    {
        return '/api/callbacks/messaging/'.($integration ?? $this->integration)->callback_key;
    }

    public function test_a_success_report_marks_the_message_delivered(): void
    {
        $this->fakeAfricasTalking();
        $message = $this->sent($this->account);

        $this->post($this->url(), ['id' => 'ATXid_1', 'status' => 'Buffered'])->assertOk();
        $this->assertSame(MessageStatus::Sent, $this->reload($message)->status);

        $this->post($this->url(), ['id' => 'ATXid_1', 'status' => 'Success', 'phoneNumber' => '+256700123456'])->assertOk();
        $this->post($this->url(), ['id' => 'ATXid_1', 'status' => 'Failed'])->assertOk();

        $message = $this->reload($message);
        $this->assertSame(MessageStatus::Delivered, $message->status);
        $this->assertNotNull($message->delivered_at);
    }

    public function test_a_failure_report_records_the_reason(): void
    {
        $this->fakeAfricasTalking();
        $message = $this->sent($this->account);

        $this->post($this->url(), ['id' => 'ATXid_1', 'status' => 'Failed', 'failureReason' => 'AbsentSubscriber'])->assertOk();

        $message = $this->reload($message);
        $this->assertSame(MessageStatus::Failed, $message->status);
        $this->assertSame('AbsentSubscriber', $message->error);
    }

    public function test_reports_only_touch_the_integrations_account(): void
    {
        $other = $this->account('Other');
        $foreign = $this->africasTalking($other);
        $this->fakeAfricasTalking();
        $message = $this->sent($this->account);

        $this->post($this->url($foreign), ['id' => 'ATXid_1', 'status' => 'Success'])->assertOk();

        $this->assertSame(MessageStatus::Sent, $this->reload($message)->status);
    }

    public function test_unknown_or_invalid_callbacks_are_rejected(): void
    {
        $this->post('/api/callbacks/messaging/'.Str::uuid(), ['id' => 'x', 'status' => 'Success'])->assertNotFound();
        $this->post('/api/callbacks/messaging/not-a-uuid', ['id' => 'x', 'status' => 'Success'])->assertNotFound();

        $payment = app(TenantContext::class)->runAs($this->account, fn () => Integration::query()->create(['kind' => IntegrationKind::Payment, 'provider' => 'africastalking']));
        $this->post($this->url($payment), ['id' => 'x', 'status' => 'Success'])->assertNotFound();

        $this->post($this->url(), ['status' => 'Success'])->assertStatus(422);
        $this->post($this->url(), ['id' => 'x', 'status' => 'Mystery'])->assertStatus(422);
    }

    public function test_callbacks_are_throttled(): void
    {
        config(['messaging.callbacks.rate_limit_per_minute' => 2]);

        $this->post($this->url(), ['id' => 'x', 'status' => 'Sent'])->assertOk();
        $this->post($this->url(), ['id' => 'x', 'status' => 'Sent'])->assertOk();
        $this->post($this->url(), ['id' => 'x', 'status' => 'Sent'])->assertStatus(429);
    }
}
