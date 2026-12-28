<?php

namespace Tests\Feature\Payments;

use App\Contracts\PaymentService;
use App\Contracts\SubscriberService;
use App\Data\PaymentRequest;
use App\Enums\IntegrationKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Models\Account;
use App\Models\Integration;
use App\Models\Package;
use App\Models\Payment;
use App\Models\ServiceExtension;
use App\Models\Subscriber;
use App\Models\User;
use App\Support\Money;
use App\Tenancy\TenantContext;
use Mockery\MockInterface;

trait CreatesPayments
{
    protected Account $account;

    protected MockInterface $subscriberService;

    protected function setUpPayments(): void
    {
        config(['payments.simulator.auto_settle' => false]);
        foreach (['client_id', 'client_secret', 'wallet_id', 'callback_secret'] as $field) {
            config(['payments.iotec.'.$field => null]);
        }

        $this->account = $this->makeAccount();
        $this->subscriberService = $this->mock(SubscriberService::class);
        $this->subscriberService->shouldReceive('renew')->byDefault()->andReturnUsing(
            fn () => (new ServiceExtension)->forceFill(['id' => 1, 'new_expires_at' => now()->addMonth()])
        );
        $this->useTenant($this->account);
    }

    protected function makeAccount(string $name = 'Acme'): Account
    {
        return app(TenantContext::class)->acrossAccounts(fn () => Account::query()->create(['company_name' => $name]));
    }

    protected function member(string $role = 'owner', ?Account $account = null): User
    {
        return User::factory()->create(['account_id' => ($account ?? $this->account)->id, 'role' => $role]);
    }

    protected function useTenant(?Account $account): void
    {
        app(TenantContext::class)->set($account);
    }

    protected function as(Account $account, callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($account, $callback);
    }

    protected function subscriber(array $attributes = [], ?Account $account = null): Subscriber
    {
        return $this->as($account ?? $this->account, fn () => Subscriber::factory()->create($attributes + ['phone' => '+256700123456']));
    }

    protected function package(array $attributes = [], ?Account $account = null): Package
    {
        return $this->as($account ?? $this->account, fn () => Package::factory()->create($attributes));
    }

    protected function service(): PaymentService
    {
        return app(PaymentService::class);
    }

    protected function request(?Subscriber $subscriber = null, array $overrides = []): PaymentRequest
    {
        return new PaymentRequest(...($overrides + [
            'amount' => new Money(50000, 'UGX'),
            'method' => PaymentMethod::MobileMoney,
            'purpose' => PaymentPurpose::Renewal,
            'subscriber' => $subscriber,
        ]));
    }

    protected function manual(?Subscriber $subscriber = null, array $overrides = []): Payment
    {
        return $this->service()->recordManual($this->request($subscriber, $overrides + ['method' => PaymentMethod::Cash]));
    }

    protected function iotecCredentials(): array
    {
        return [
            'client_id' => 'test-client',
            'client_secret' => 'test-secret-value',
            'wallet_id' => '5e83b187-801e-410e-b76e-f491928547e0',
            'callback_secret' => 'callback-secret-value-123',
        ];
    }

    protected function iotecIntegration(?Account $account = null, ?array $credentials = null): Integration
    {
        return $this->as($account ?? $this->account, fn () => Integration::query()->create([
            'kind' => IntegrationKind::Payment,
            'provider' => 'iotec',
            'credentials' => $credentials ?? $this->iotecCredentials(),
        ]));
    }

    protected function eventTypes(Payment $payment): array
    {
        return $payment->events()->orderBy('id')->pluck('type')->all();
    }
}
