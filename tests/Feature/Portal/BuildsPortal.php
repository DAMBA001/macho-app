<?php

namespace Tests\Feature\Portal;

use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\NetworkSession;
use App\Models\Package;
use App\Models\Site;
use App\Models\Subscriber;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

trait BuildsPortal
{
    protected Account $account;

    protected Package $package;

    protected Subscriber $subscriber;

    protected function setUpPortal(): void
    {
        config([
            'payments.simulator.auto_settle' => false,
            'messaging.africastalking.api_key' => null,
            'portal.url' => 'https://portal.example.com',
            'portal.enabled_by_default' => true,
        ]);

        foreach (['client_id', 'client_secret', 'wallet_id', 'callback_secret'] as $field) {
            config(['payments.iotec.'.$field => null]);
        }

        $this->account = $this->workspace();
        $this->package = $this->as($this->account, fn () => Package::factory()->create(['name' => 'Home 10']));
        $this->subscriber = $this->customer($this->account, ['username' => 'alice', 'name' => 'Alice Nakato', 'phone' => '+256700123456']);
    }

    protected function workspace(string $name = 'Acme', array $attributes = []): Account
    {
        return app(TenantContext::class)->acrossAccounts(fn () => Account::query()->create($attributes + ['company_name' => $name]));
    }

    protected function customer(?Account $account = null, array $attributes = []): Subscriber
    {
        $account ??= $this->account;

        return $this->as($account, fn () => Subscriber::factory()->create($attributes + [
            'package_id' => $account->is($this->account) ? $this->package->id : Package::factory()->create()->id,
        ]));
    }

    protected function member(string $role = 'owner', ?Account $account = null): User
    {
        return User::factory()->create(['account_id' => ($account ?? $this->account)->id, 'role' => $role]);
    }

    protected function router(?Account $account = null): MikrotikDevice
    {
        return $this->as($account ?? $this->account, function () {
            $site = Site::query()->create(['name' => 'Site '.Str::random(5), 'status' => 'active']);

            return MikrotikDevice::query()->create([
                'site_id' => $site->id,
                'name' => 'Router '.Str::random(5),
                'host' => '8.8.4.4',
                'ssh_port' => 22,
                'username' => 'admin',
                'connection_type' => 'ssh',
                'status' => 'pending',
            ]);
        });
    }

    protected function networkSession(Subscriber $subscriber, MikrotikDevice $router, array $attributes = []): NetworkSession
    {
        $key = Str::random(12);

        return app(TenantContext::class)->runAs((int) $subscriber->account_id, fn () => NetworkSession::query()->create($attributes + [
            'mikrotik_device_id' => $router->id,
            'subscriber_id' => $subscriber->id,
            'session_key' => $key,
            'acct_session_id' => $key,
            'username' => $subscriber->username,
            'service_type' => 'pppoe',
            'started_at' => now()->subHour(),
            'last_update_at' => now(),
            'upload_bytes' => 100_000_000,
            'download_bytes' => 400_000_000,
        ]));
    }

    protected function as(Account $account, callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($account, $callback);
    }

    protected function url(string $name = 'home', array $parameters = [], ?Account $account = null): string
    {
        return route('portal.'.$name, ['slug' => ($account ?? $this->account)->slug] + $parameters, false);
    }

    protected function signIn(?Subscriber $subscriber = null, ?Account $account = null): void
    {
        $subscriber ??= $this->subscriber;

        $this->post($this->url('login.store', [], $account), [
            'username' => $subscriber->username,
            'password' => $subscriber->access_password,
        ])->assertRedirect($this->url('home', [], $account));
    }

    protected function newBrowser(): void
    {
        Auth::forgetGuards();
        $this->flushSession();
        app(TenantContext::class)->set(null);
    }
}
