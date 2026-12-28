<?php

namespace Tests\Feature\Packages;

use App\Contracts\SessionController;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\MikrotikDevice;
use App\Models\NetworkSession;
use App\Models\Package;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Packages\PackageUnits;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Foundation\CreatesMonitoringAccount;
use Tests\TestCase;

class PackagePolicyTest extends TestCase
{
    use CreatesMonitoringAccount, RefreshDatabase;

    private User $owner;

    private Account $account;

    private MikrotikDevice $router;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        [$this->owner, $this->account, , $this->router] = $this->monitoringAccount();
        app(TenantContext::class)->set($this->account);
    }

    public function test_pppoe_packages_store_grace_and_a_throttling_fair_use_policy(): void
    {
        $this->actingAs($this->owner)->post(route('packages.store'), $this->form([
            'grace' => '2',
            'grace_unit' => 'days',
            'fup_enabled' => '1',
            'fup_limit' => '100',
            'fup_limit_unit' => 'gb',
            'fup_action' => 'throttle',
            'fup_download' => '1',
            'fup_upload' => '0.5',
        ]))->assertSessionHasNoErrors();

        $package = Package::query()->sole();
        $this->assertSame(2880, $package->grace_minutes);
        $this->assertSame(100_000_000_000, $package->fup_limit_bytes);
        $this->assertSame('throttle', $package->fup_action);
        $this->assertSame('cycle', $package->fup_period);
        $this->assertSame(1000, $package->fup_download_kbps);
        $this->assertSame(500, $package->fup_upload_kbps);

        $this->get(route('packages.index'))->assertSee('2 days grace')->assertSee('Fair use: 1 Mbps / 500 kbps after 100 GB');
        $this->get(route('packages.edit', $package))->assertOk()->assertSee('value="100"', false);

        $this->patch(route('packages.update', $package), $this->form([
            'grace' => '',
            'grace_unit' => 'days',
            'fup_enabled' => '1',
            'fup_limit' => '50',
            'fup_limit_unit' => 'gb',
            'fup_action' => 'block',
            'fup_download' => '1',
            'fup_upload' => '0.5',
        ]))->assertSessionHasNoErrors();

        $package->refresh();
        $this->assertSame(0, $package->grace_minutes);
        $this->assertSame('block', $package->fup_action);
        $this->assertNull($package->fup_download_kbps);
        $this->assertSame('block', AuditLog::query()->where('action', 'package.updated')->sole()->new_values['fup_action']);

        $this->patch(route('packages.update', $package), $this->form(['fup_enabled' => '0', 'fup_limit' => '50']))->assertSessionHasNoErrors();
        $package->refresh();
        $this->assertNull($package->fup_limit_bytes);
        $this->assertNull($package->fup_action);
        $this->assertNull($package->fup_period);
    }

    public function test_grace_is_only_kept_on_pppoe_packages(): void
    {
        $this->actingAs($this->owner)->post(route('packages.store'), $this->form([
            'type' => 'hotspot', 'grace' => '3', 'grace_unit' => 'hours',
        ]))->assertSessionHasNoErrors();

        $this->assertSame(0, Package::query()->sole()->grace_minutes);
    }

    public function test_invalid_policies_are_rejected(): void
    {
        $this->actingAs($this->owner);
        $fup = ['fup_enabled' => '1', 'fup_limit' => '10', 'fup_limit_unit' => 'gb', 'fup_action' => 'throttle', 'fup_download' => '1', 'fup_upload' => '0.5'];

        $cases = [
            [['grace' => '91', 'grace_unit' => 'days'], 'grace'],
            [['grace' => '-1', 'grace_unit' => 'days'], 'grace'],
            [['grace' => '2', 'grace_unit' => 'weeks'], 'grace_unit'],
            [['fup_enabled' => '1'], 'fup_limit'],
            [['fup_action' => 'pause'] + $fup, 'fup_action'],
            [['fup_download' => '10'] + $fup, 'fup_download'],
            [['fup_upload' => ''] + $fup, 'fup_upload'],
            [['data_cap' => '10'] + $fup, 'fup_limit'],
            [['fup_limit' => ['1']] + $fup, 'fup_limit'],
            [['fup_action' => ['block']] + $fup, 'fup_action'],
        ];

        foreach ($cases as [$overrides, $field]) {
            $this->from(route('packages.create'))->post(route('packages.store'), $this->form($overrides))->assertSessionHasErrors($field);
            $this->get(route('packages.create'))->assertOk();
        }

        $this->assertSame(0, Package::query()->count());
    }

    public function test_changing_grace_updates_subscribers_with_time_left(): void
    {
        $package = Package::factory()->create();
        $active = Subscriber::factory()->create(['package_id' => $package->id, 'expires_at' => now()->addDay()]);
        $expired = Subscriber::factory()->create(['package_id' => $package->id, 'expires_at' => now()->subHour()]);

        $this->actingAs($this->owner)->patch(route('packages.update', $package), $this->form(['grace' => '6', 'grace_unit' => 'hours']))
            ->assertSessionHasNoErrors();

        $this->assertTrue($active->fresh()->grace_until->equalTo(now()->addDay()->addHours(6)));
        $this->assertNull($expired->fresh()->grace_until);
        $this->assertSame(1, AuditLog::query()->where('action', 'package.grace_applied')->sole()->context['subscribers']);

        $this->patch(route('packages.update', $package), $this->form(['grace' => '', 'grace_unit' => 'hours']))->assertSessionHasNoErrors();
        $this->assertNull($active->fresh()->grace_until);
    }

    public function test_adding_fair_use_reconnects_subscribers_already_over_the_limit(): void
    {
        $package = Package::factory()->create();
        $over = Subscriber::factory()->create(['package_id' => $package->id, 'data_used_bytes' => 2_000_000_000]);
        $under = Subscriber::factory()->create(['package_id' => $package->id, 'data_used_bytes' => 10]);
        $session = $this->online($over);
        $this->online($under);

        $this->mock(SessionController::class)
            ->shouldReceive('disconnect')
            ->once()
            ->withArgs(fn (NetworkSession $target) => $target->is($session));

        $this->actingAs($this->owner)->patch(route('packages.update', $package), $this->form([
            'fup_enabled' => '1', 'fup_limit' => '1', 'fup_limit_unit' => 'gb', 'fup_action' => 'block',
        ]))->assertSessionHasNoErrors();
    }

    public function test_policies_need_permission_and_stay_in_their_account(): void
    {
        $package = Package::factory()->create();
        $payload = $this->form(['grace' => '1', 'grace_unit' => 'days']);

        $tenant = app(TenantContext::class);
        $tenant->set(null);
        [, $other] = $this->monitoringAccount('Rival');
        $foreign = $tenant->runAs($other, fn () => Package::factory()->create());
        $tenant->set($this->account);

        $this->actingAs($this->member($this->account, 'finance'))->patch(route('packages.update', $package), $payload)->assertForbidden();
        $this->assertSame(0, $package->fresh()->grace_minutes);

        $this->actingAs($this->owner)->patch(route('packages.update', $foreign), $payload)->assertNotFound();
        $this->assertSame(0, $tenant->runAs($other, fn () => $foreign->fresh()->grace_minutes));
    }

    public function test_grace_labels(): void
    {
        $this->assertSame('1 day', PackageUnits::grace(1440));
        $this->assertSame('3 hours', PackageUnits::grace(180));
        $this->assertSame('45 minutes', PackageUnits::grace(45));
    }

    private function online(Subscriber $subscriber): NetworkSession
    {
        return NetworkSession::query()->create([
            'account_id' => $this->account->id,
            'mikrotik_device_id' => $this->router->id,
            'subscriber_id' => $subscriber->id,
            'session_key' => 'key-'.$subscriber->id,
            'acct_session_id' => 'acct-'.$subscriber->id,
            'username' => $subscriber->username,
            'service_type' => 'pppoe',
            'started_at' => now(),
            'last_update_at' => now(),
        ]);
    }

    private function form(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Home Fibre',
            'type' => 'pppoe',
            'status' => 'live',
            'price' => '50000',
            'duration_value' => '1',
            'duration_unit' => 'month',
            'speed_unit' => 'mbps',
            'download' => '10',
            'upload' => '5',
            'burst_enabled' => '0',
            'data_cap' => '',
            'data_cap_unit' => 'gb',
            'device_limit' => '1',
        ], $overrides);
    }
}
