<?php

namespace Tests\Feature\Operations;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Site;
use App\Models\Subscriber;
use App\Models\User;
use App\Tenancy\TenantContext;

trait CreatesOperations
{
    protected Account $account;

    protected User $owner;

    protected function setUpOperations(): void
    {
        $this->account = $this->makeAccount();
        $this->owner = $this->member();
        app(TenantContext::class)->set($this->account);
    }

    protected function makeAccount(string $name = 'Acme', array $attributes = []): Account
    {
        return app(TenantContext::class)->acrossAccounts(fn () => Account::query()->create($attributes + ['company_name' => $name]));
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

    protected function site(string $name = 'Main site', ?Account $account = null): Site
    {
        return $this->as($account ?? $this->account, fn () => Site::query()->create(['name' => $name, 'status' => 'active']));
    }

    protected function audited(string $action): int
    {
        return AuditLog::query()->where('action', $action)->count();
    }
}
