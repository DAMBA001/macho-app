<?php

namespace Tests\Feature\Developer;

use App\Models\Account;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Webhook;
use App\Services\Developer\ApiAbilities;
use App\Services\Developer\ApiTokens;
use App\Services\Developer\HostResolver;
use App\Services\Developer\WebhookEvents;
use App\Tenancy\TenantContext;

trait CreatesDeveloper
{
    protected Account $account;

    protected User $owner;

    protected HostResolver $resolver;

    protected function setUpDeveloper(): void
    {
        $this->account = $this->makeAccount();
        $this->owner = $this->member();
        app(TenantContext::class)->set($this->account);

        $this->resolver = new class extends HostResolver
        {
            /** @var array<string, list<string>> */
            public array $hosts = [];

            public function resolve(string $host): array
            {
                return $this->hosts[$host] ?? ['93.184.216.34'];
            }
        };

        $this->app->instance(HostResolver::class, $this->resolver);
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

    /** @return array{0: ApiToken, 1: string} */
    protected function token(?array $abilities = null, ?User $user = null): array
    {
        $user ??= $this->owner;

        return app(TenantContext::class)->runAs((int) $user->account_id, fn () => app(ApiTokens::class)
            ->create($user, 'Integration', $abilities ?? array_keys(ApiAbilities::all())));
    }

    protected function webhook(array $attributes = [], ?Account $account = null): Webhook
    {
        return $this->as($account ?? $this->account, fn () => Webhook::query()->create($attributes + [
            'name' => 'CRM',
            'url' => 'https://hooks.example.com/macho',
            'secret' => 'whsec_test',
            'events' => WebhookEvents::names(),
            'is_active' => true,
        ]));
    }

    protected function audited(string $action): int
    {
        return AuditLog::query()->where('action', $action)->count();
    }
}
