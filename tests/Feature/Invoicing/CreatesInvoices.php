<?php

namespace Tests\Feature\Invoicing;

use App\Contracts\InvoiceService;
use App\Contracts\PaymentService;
use App\Data\InvoiceLine;
use App\Data\PaymentRequest;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\User;
use App\Support\Money;
use App\Tenancy\TenantContext;

trait CreatesInvoices
{
    protected Account $account;

    protected function setUpInvoicing(): void
    {
        foreach (['client_id', 'client_secret', 'wallet_id', 'callback_secret'] as $field) {
            config(['payments.iotec.'.$field => null]);
        }

        $this->account = $this->makeAccount();
        $this->useTenant($this->account);
    }

    protected function makeAccount(string $name = 'Acme', array $attributes = []): Account
    {
        return app(TenantContext::class)->acrossAccounts(fn () => Account::query()->create($attributes + ['company_name' => $name]));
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

    protected function invoices(): InvoiceService
    {
        return app(InvoiceService::class);
    }

    protected function payments(): PaymentService
    {
        return app(PaymentService::class);
    }

    protected function line(int $price = 50000, int $quantity = 1, string $description = 'Installation'): InvoiceLine
    {
        return new InvoiceLine($description, new Money($price, 'UGX'), $quantity);
    }

    protected function invoice(?Subscriber $subscriber = null, int $amount = 50000): Invoice
    {
        $subscriber ??= $this->subscriber();

        return $this->as(Account::query()->findOrFail($subscriber->account_id),
            fn () => $this->invoices()->create($subscriber, [$this->line($amount)], now()->addDays(7)));
    }

    protected function paymentRequest(Invoice $invoice, int $amount, array $overrides = []): PaymentRequest
    {
        return new PaymentRequest(...($overrides + [
            'amount' => new Money($amount, 'UGX'),
            'method' => PaymentMethod::Cash,
            'purpose' => PaymentPurpose::Invoice,
            'invoice' => $invoice,
        ]));
    }

    protected function pay(Invoice $invoice, int $amount, array $overrides = []): Payment
    {
        return $this->payments()->recordManual($this->paymentRequest($invoice, $amount, $overrides));
    }

    protected function audited(string $action): int
    {
        return AuditLog::query()->where('action', $action)->count();
    }
}
