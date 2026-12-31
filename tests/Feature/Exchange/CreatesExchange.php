<?php

namespace Tests\Feature\Exchange;

use App\Enums\RouterConnectionStatus;
use App\Enums\RouterMode;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\NetworkSession;
use App\Models\Payment;
use App\Models\RouterConnection;
use App\Models\Site;
use App\Models\Subscriber;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;

trait CreatesExchange
{
    protected Account $account;

    protected User $owner;

    protected function setUpExchange(): void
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

    protected function payment(array $attributes = [], ?Account $account = null): Payment
    {
        return $this->as($account ?? $this->account, fn () => Payment::factory()->create($attributes));
    }

    protected function router(string $name = 'Main Router', array $attributes = [], ?Account $account = null): MikrotikDevice
    {
        return $this->as($account ?? $this->account, function () use ($name, $attributes) {
            $site = Site::query()->create(['name' => $name.' Site', 'status' => 'active']);

            $router = MikrotikDevice::query()->create($attributes + [
                'site_id' => $site->id,
                'name' => $name,
                'host' => '8.8.4.4',
                'ssh_port' => 22,
                'username' => 'router-admin',
                'encrypted_password' => 'router-secret',
                'connection_type' => 'ssh',
                'status' => 'online',
            ]);

            RouterConnection::query()->create([
                'mikrotik_device_id' => $router->id,
                'mode' => RouterMode::Managed,
                'status' => RouterConnectionStatus::Online,
                'tunnel_ip' => '10.200.'.intdiv($router->id, 250).'.'.(2 + $router->id % 250),
                'radius_secret' => 'radius-secret-'.$router->id,
            ]);

            return $router;
        });
    }

    protected function networkSession(MikrotikDevice $router, ?Subscriber $subscriber = null, array $attributes = []): NetworkSession
    {
        $key = Str::random(10);

        return app(TenantContext::class)->runAs((int) $router->account_id, fn () => NetworkSession::query()->create($attributes + [
            'mikrotik_device_id' => $router->id,
            'subscriber_id' => $subscriber?->id,
            'session_key' => $key,
            'acct_session_id' => '81'.$key,
            'username' => $subscriber?->username ?? 'user-'.$key,
            'service_type' => $subscriber?->type->value ?? 'pppoe',
            'framed_ip' => '10.10.0.5',
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'started_at' => now()->subHour(),
            'last_update_at' => now()->subMinute(),
            'upload_bytes' => 1000,
            'download_bytes' => 5000,
        ]));
    }
}
