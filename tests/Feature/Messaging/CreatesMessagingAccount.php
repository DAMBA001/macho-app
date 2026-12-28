<?php

namespace Tests\Feature\Messaging;

use App\Data\OutboundMessage;
use App\Enums\IntegrationKind;
use App\Enums\MessageChannel;
use App\Models\Account;
use App\Models\Integration;
use App\Models\Message;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Messaging\AfricasTalkingGateway;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

trait CreatesMessagingAccount
{
    private function account(string $name = 'Acme', array $attributes = []): Account
    {
        return app(TenantContext::class)->acrossAccounts(fn () => Account::query()->create($attributes + ['company_name' => $name]));
    }

    private function member(Account $account, string $role = 'owner'): User
    {
        return User::factory()->create(['account_id' => $account->id, 'role' => $role]);
    }

    private function useTenant(?Account $account): void
    {
        app(TenantContext::class)->set($account);
    }

    private function subscriber(Account $account, array $attributes = []): Subscriber
    {
        return app(TenantContext::class)->runAs($account, fn () => Subscriber::factory()->create($attributes + ['account_id' => $account->id]));
    }

    private function messages(Account $account): Collection
    {
        return app(TenantContext::class)->runAs($account, fn () => Message::query()->with('integration')->orderBy('id')->get());
    }

    private function sms(string $recipient = '+256700123456', string $body = 'Hello', ?string $dedupe = null, ?Subscriber $subscriber = null): OutboundMessage
    {
        return new OutboundMessage(MessageChannel::Sms, $recipient, $body, subscriber: $subscriber, dedupeKey: $dedupe);
    }

    private function africasTalking(Account $account, string $key = 'account-api-key'): Integration
    {
        return app(TenantContext::class)->runAs($account, fn () => Integration::query()->create([
            'kind' => IntegrationKind::Sms,
            'provider' => AfricasTalkingGateway::KEY,
            'credentials' => ['username' => 'sandbox', 'api_key' => $key],
        ]));
    }

    private function fakeAfricasTalking(string $id = 'ATXid_1', int $code = 101, string $status = 'Success'): void
    {
        Http::fake([
            'api.sandbox.africastalking.com/*' => Http::response([
                'SMSMessageData' => [
                    'Message' => 'Sent to 1/1 Total Cost: UGX 35.0000',
                    'Recipients' => [[
                        'statusCode' => $code,
                        'number' => '+256700123456',
                        'status' => $status,
                        'cost' => 'UGX 35.0000',
                        'messageId' => $id,
                    ]],
                ],
            ], 201),
        ]);
    }
}
