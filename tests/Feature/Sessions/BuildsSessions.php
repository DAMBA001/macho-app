<?php

namespace Tests\Feature\Sessions;

use App\Enums\RouterConnectionStatus;
use App\Enums\RouterMode;
use App\Models\AccessAttempt;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\NetworkSession;
use App\Models\RouterConnection;
use App\Models\Site;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Sessions\DisconnectTransport;
use App\Services\Sessions\FakeDisconnectTransport;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait BuildsSessions
{
    private function account(string $name = 'Acme'): Account
    {
        return app(TenantContext::class)->acrossAccounts(fn () => Account::query()->create(['company_name' => $name, 'status' => 'trial']));
    }

    private function member(Account $account, string $role = 'owner'): User
    {
        return User::factory()->create(['account_id' => $account->id, 'role' => $role]);
    }

    private function tenant(?Account $account): void
    {
        app(TenantContext::class)->set($account);
    }

    private function router(Account $account, string $name = 'Main Router', bool $connected = true): MikrotikDevice
    {
        return app(TenantContext::class)->runAs($account, function () use ($account, $name, $connected) {
            $site = Site::query()->create(['account_id' => $account->id, 'name' => $name.' Site', 'status' => 'active']);

            $router = MikrotikDevice::query()->create([
                'account_id' => $account->id,
                'site_id' => $site->id,
                'name' => $name,
                'host' => '8.8.4.4',
                'ssh_port' => 22,
                'username' => 'admin',
                'connection_type' => 'ssh',
                'status' => 'online',
            ]);

            if ($connected) {
                RouterConnection::query()->create([
                    'account_id' => $account->id,
                    'mikrotik_device_id' => $router->id,
                    'mode' => RouterMode::Managed,
                    'status' => RouterConnectionStatus::Online,
                    'tunnel_ip' => '10.200.'.intdiv($router->id, 250).'.'.(2 + $router->id % 250),
                    'radius_secret' => 'radius-secret-'.$router->id,
                ]);
            }

            return $router;
        });
    }

    private function subscriber(Account $account, array $attributes = []): Subscriber
    {
        return app(TenantContext::class)->runAs($account, fn () => Subscriber::factory()->create($attributes + [
            'account_id' => $account->id,
            'created_at' => now()->subDays(10),
        ]));
    }

    private function online(MikrotikDevice $router, ?Subscriber $subscriber = null, array $attributes = []): NetworkSession
    {
        $key = Str::random(8);

        $id = DB::table('network_sessions')->insertGetId($attributes + [
            'account_id' => $router->account_id,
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
            'upload_bytes' => 2_000_000,
            'download_bytes' => 1_500_000_000,
        ]);

        return $this->reload($id);
    }

    private function reload(int $id): NetworkSession
    {
        return app(TenantContext::class)->acrossAccounts(fn () => NetworkSession::query()->findOrFail($id));
    }

    private function refusal(MikrotikDevice $router, string $reason, array $attributes = []): AccessAttempt
    {
        return app(TenantContext::class)->runAs((int) $router->account_id, fn () => AccessAttempt::query()->create($attributes + [
            'account_id' => $router->account_id,
            'mikrotik_device_id' => $router->id,
            'username' => 'refused-user',
            'mac_address' => '11:22:33:44:55:66',
            'accepted' => false,
            'reason' => $reason,
        ]));
    }

    private function transport(): FakeDisconnectTransport
    {
        return app(DisconnectTransport::class);
    }
}
