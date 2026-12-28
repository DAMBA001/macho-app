<?php

namespace Tests\Feature\Support;

use App\Contracts\TicketService;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\Package;
use App\Models\Subscriber;
use App\Models\Ticket;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

trait CreatesSupport
{
    protected Account $account;

    protected User $owner;

    protected function setUpSupport(): void
    {
        $this->account = $this->makeAccount();
        $this->owner = $this->member();
        app(TenantContext::class)->set($this->account);
    }

    protected function makeAccount(string $name = 'Acme'): Account
    {
        return app(TenantContext::class)->acrossAccounts(fn () => Account::query()->create(['company_name' => $name]));
    }

    protected function member(string $role = 'owner', ?Account $account = null): User
    {
        return User::factory()->create(['account_id' => ($account ?? $this->account)->id, 'role' => $role]);
    }

    protected function as(Account $account, callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($account, $callback);
    }

    protected function subscriber(array $attributes = [], ?Account $account = null): Subscriber
    {
        return $this->as($account ?? $this->account, fn () => Subscriber::factory()->create($attributes));
    }

    protected function package(array $attributes = [], ?Account $account = null): Package
    {
        return $this->as($account ?? $this->account, fn () => Package::factory()->create($attributes));
    }

    protected function ticket(array $attributes = [], ?Account $account = null): Ticket
    {
        return $this->as($account ?? $this->account, fn () => Ticket::factory()->create($attributes));
    }

    protected function lead(array $attributes = [], ?Account $account = null): Lead
    {
        return $this->as($account ?? $this->account, fn () => Lead::factory()->create($attributes));
    }

    protected function tickets(): TicketService
    {
        return app(TicketService::class);
    }

    protected function audited(string $action): int
    {
        return AuditLog::query()->where('action', $action)->count();
    }

    protected function deny(string $permission): void
    {
        Gate::before(fn ($user, string $ability) => $ability === $permission ? false : null);
    }

    protected function assertInvalid(string $field, callable $callback): void
    {
        try {
            $callback();
            $this->fail("Expected a validation error on {$field}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }
}
