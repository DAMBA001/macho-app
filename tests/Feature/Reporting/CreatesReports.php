<?php

namespace Tests\Feature\Reporting;

use App\Models\Account;
use App\Models\LedgerEntry;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Site;
use App\Models\Subscriber;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait CreatesReports
{
    protected Account $account;

    protected User $owner;

    protected function setUpReports(): void
    {
        // 12:00 in Kampala.
        $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00:00', 'UTC'));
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

    protected function site(string $name = 'Main site', ?Account $account = null): Site
    {
        return $this->as($account ?? $this->account, fn () => Site::query()->create(['name' => $name, 'status' => 'active']));
    }

    protected function router(string $name = 'Main router', ?Site $site = null, ?Account $account = null): MikrotikDevice
    {
        $account ??= $this->account;
        $site ??= $this->site($name.' site', $account);

        return $this->as($account, fn () => MikrotikDevice::query()->create([
            'site_id' => $site->id,
            'name' => $name,
            'host' => '8.8.4.4',
            'ssh_port' => 22,
            'username' => 'admin',
            'connection_type' => 'ssh',
            'status' => 'online',
        ]));
    }

    protected function package(string $name, ?Account $account = null): Package
    {
        return $this->as($account ?? $this->account, fn () => Package::factory()->create(['name' => $name]));
    }

    protected function subscriber(array $attributes = [], ?Account $account = null): Subscriber
    {
        return $this->as($account ?? $this->account, fn () => Subscriber::factory()->create($attributes));
    }

    protected function online(MikrotikDevice $router, ?Subscriber $subscriber, array $attributes = []): void
    {
        $key = Str::random(10);
        DB::table('network_sessions')->insert($attributes + [
            'account_id' => $router->account_id,
            'mikrotik_device_id' => $router->id,
            'subscriber_id' => $subscriber?->id,
            'session_key' => $key,
            'acct_session_id' => $key,
            'username' => $subscriber?->username ?? 'user-'.$key,
            'started_at' => now()->subHour()->format('Y-m-d H:i:s'),
            'last_update_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    protected function sale(int $amount, array $attributes = [], ?CarbonInterface $at = null, ?Account $account = null): Payment
    {
        $at = CarbonImmutable::instance($at ?? now())->utc();

        return $this->as($account ?? $this->account, function () use ($amount, $attributes, $at) {
            $payment = Payment::factory()->create($attributes + ['amount_minor' => $amount, 'status' => 'confirmed', 'confirmed_at' => $at]);

            LedgerEntry::query()->create([
                'payment_id' => $payment->id,
                'subscriber_id' => $payment->subscriber_id,
                'invoice_id' => $payment->invoice_id,
                'type' => 'payment',
                'amount_minor' => $amount,
                'currency' => $payment->currency,
                'idempotency_key' => 'payment:'.$payment->id,
                'occurred_at' => $at,
            ]);

            return $payment;
        });
    }

    protected function reverse(Payment $payment, ?CarbonInterface $at = null): void
    {
        $entry = LedgerEntry::query()->where('payment_id', $payment->id)->firstOrFail();

        LedgerEntry::query()->create([
            'payment_id' => $payment->id,
            'subscriber_id' => $payment->subscriber_id,
            'reverses_entry_id' => $entry->id,
            'type' => 'reversal',
            'amount_minor' => -$entry->amount_minor,
            'currency' => $entry->currency,
            'idempotency_key' => 'reversal:'.$entry->id,
            'occurred_at' => CarbonImmutable::instance($at ?? now())->utc(),
        ]);
    }

    protected function kampala(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'Africa/Kampala')->utc();
    }
}
