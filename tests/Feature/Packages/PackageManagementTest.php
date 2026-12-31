<?php

namespace Tests\Feature\Packages;

use App\Enums\DurationUnit;
use App\Enums\PackageStatus;
use App\Enums\PackageType;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Packages\PackageUnits;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Foundation\CreatesMonitoringAccount;
use Tests\TestCase;

class PackageManagementTest extends TestCase
{
    use CreatesMonitoringAccount, RefreshDatabase;

    private User $owner;

    private Account $account;

    private MikrotikDevice $router;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->owner, $this->account, , $this->router] = $this->monitoringAccount();
        app(TenantContext::class)->set($this->account);
    }

    private function form(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Daily Pass',
            'description' => 'One day of Wi-Fi',
            'type' => 'hotspot',
            'status' => 'live',
            'price' => '1500',
            'duration_value' => '1',
            'duration_unit' => 'day',
            'speed_unit' => 'mbps',
            'download' => '10',
            'upload' => '2.5',
            'burst_enabled' => '0',
            'data_cap' => '',
            'data_cap_unit' => 'gb',
            'device_limit' => '1',
        ], $overrides);
    }

    private function burst(array $overrides = []): array
    {
        return array_merge([
            'burst_enabled' => '1',
            'burst_download' => '20',
            'burst_upload' => '5',
            'burst_threshold_download' => '8',
            'burst_threshold_upload' => '2',
            'burst_seconds' => '16',
        ], $overrides);
    }

    private function audit(string $action): AuditLog
    {
        return AuditLog::query()->where('action', $action)->latest('id')->firstOrFail();
    }

    public function test_list_shows_packages_in_order_and_filters(): void
    {
        Package::factory()->create(['name' => 'Second Plan', 'sort_order' => 2]);
        Package::factory()->hotspot()->hidden()->create(['name' => 'First Plan', 'sort_order' => 1]);

        $this->actingAs($this->owner)->get(route('packages.index'))
            ->assertOk()
            ->assertSeeInOrder(['First Plan', 'Second Plan'])
            ->assertSee('UGX 50,000')
            ->assertSee('1 calendar month')
            ->assertSee('10 Mbps')
            ->assertSee('All routers');

        $this->get(route('packages.index', ['type' => 'hotspot']))->assertSee('First Plan')->assertDontSee('Second Plan');
        $this->get(route('packages.index', ['status' => 'live']))->assertSee('Second Plan')->assertDontSee('First Plan');
        $this->get(route('packages.index', ['status' => 'off']))->assertOk()->assertSee('No matching packages');
        $this->get('/packages?type[]=x&status[]=y')->assertOk()->assertSee('First Plan');
    }

    public function test_empty_list_and_create_form(): void
    {
        $this->actingAs($this->owner)->get(route('packages.index'))->assertOk()->assertSee('No packages yet');

        $this->get(route('packages.create'))
            ->assertOk()
            ->assertSee('value="hotspot"', false)
            ->assertSee('value="pppoe"', false)
            ->assertSee('value="data_bundle"', false)
            ->assertDontSee('value="trial"', false)
            ->assertDontSee('value="tv"', false)
            ->assertSee('Calendar months')
            ->assertSee('name="grace"', false)
            ->assertSee('name="fup_enabled"', false);
    }

    public function test_staff_can_create_each_supported_type(): void
    {
        $this->actingAs($this->owner);

        foreach (['hotspot', 'pppoe', 'data_bundle'] as $type) {
            $this->post(route('packages.store'), $this->form(['name' => $type, 'type' => $type, 'data_cap' => '1.5']))
                ->assertRedirect(route('packages.index'))
                ->assertSessionHasNoErrors();

            $package = Package::query()->where('name', $type)->firstOrFail();
            $this->assertSame($type, $package->type->value);
            $this->assertSame($this->account->id, (int) $package->account_id);
            $this->assertSame(1500, $package->price_minor);
            $this->assertSame('UGX', $package->currency);
            $this->assertSame(10000, $package->download_kbps);
            $this->assertSame(2500, $package->upload_kbps);
            $this->assertSame(1_500_000_000, $package->data_cap_bytes);
            $this->assertNull($package->burst_download_kbps);
        }

        $this->assertSame([0, 1, 2], Package::query()->ordered()->pluck('sort_order')->all());
        $this->assertSame('data_bundle', $this->audit('package.created')->new_values['type']);
    }

    public function test_trial_and_tv_types_are_rejected(): void
    {
        $this->actingAs($this->owner);

        foreach (['trial', 'tv'] as $type) {
            $this->post(route('packages.store'), $this->form(['type' => $type]))->assertSessionHasErrors('type');
        }

        $trial = Package::factory()->create(['type' => PackageType::Trial]);
        $this->get(route('packages.index'))->assertOk();
        $this->get(route('packages.edit', $trial))->assertNotFound();
        $this->patch(route('packages.update', $trial), $this->form())->assertNotFound();
    }

    public function test_prices_use_the_account_currency(): void
    {
        $this->actingAs($this->owner)->post(route('packages.store'), $this->form(['price' => '10.50']))->assertSessionHasErrors('price');
        $this->post(route('packages.store'), $this->form(['price' => '-5']))->assertSessionHasErrors('price');
        $this->post(route('packages.store'), $this->form(['price' => 'abc']))->assertSessionHasErrors('price');

        $this->account->update(['currency' => 'USD']);
        $this->post(route('packages.store'), $this->form(['price' => '12.34', 'currency' => 'UGX']))->assertSessionHasNoErrors();

        $package = Package::query()->sole();
        $this->assertSame(1234, $package->price_minor);
        $this->assertSame('USD', $package->currency);
        $this->get(route('packages.edit', $package))->assertOk()->assertSee('value="12.34"', false);
    }

    public function test_every_duration_unit_is_accepted(): void
    {
        $this->actingAs($this->owner);

        foreach (DurationUnit::cases() as $unit) {
            $this->post(route('packages.store'), $this->form(['name' => $unit->value, 'duration_unit' => $unit->value, 'duration_value' => '2']))
                ->assertSessionHasNoErrors();
            $this->assertSame($unit, Package::query()->where('name', $unit->value)->firstOrFail()->duration_unit);
        }

        $this->post(route('packages.store'), $this->form(['duration_unit' => 'year', 'duration_value' => '11']))->assertSessionHasErrors('duration_value');
        $this->post(route('packages.store'), $this->form(['duration_value' => '0']))->assertSessionHasErrors('duration_value');
    }

    public function test_burst_limits_and_kbps_input(): void
    {
        $this->actingAs($this->owner)->post(route('packages.store'), $this->form($this->burst([
            'device_limit' => '3', 'data_cap' => '500', 'data_cap_unit' => 'mb',
        ])))->assertSessionHasNoErrors();

        $package = Package::query()->sole();
        $this->assertSame(20000, $package->burst_download_kbps);
        $this->assertSame(5000, $package->burst_upload_kbps);
        $this->assertSame(8000, $package->burst_threshold_download_kbps);
        $this->assertSame(2000, $package->burst_threshold_upload_kbps);
        $this->assertSame(16, $package->burst_seconds);
        $this->assertSame(500_000_000, $package->data_cap_bytes);
        $this->assertSame(3, $package->device_limit);

        $this->patch(route('packages.update', $package), $this->form(['speed_unit' => 'kbps', 'download' => '512', 'upload' => '256']))
            ->assertSessionHasNoErrors();

        $package->refresh();
        $this->assertSame(512, $package->download_kbps);
        $this->assertNull($package->burst_download_kbps);
        $this->assertNull($package->burst_seconds);
        $this->assertNull($package->data_cap_bytes);
    }

    public function test_invalid_limits_are_rejected(): void
    {
        $this->actingAs($this->owner);

        $cases = [
            [$this->burst(['burst_download' => '10']), 'burst_download'],
            [$this->burst(['burst_threshold_upload' => '3']), 'burst_threshold_upload'],
            [$this->burst(['burst_seconds' => '']), 'burst_seconds'],
            [['type' => 'data_bundle'], 'data_cap'],
            [['download' => '0'], 'download'],
            [['download' => '1.2345'], 'download'],
            [['download' => '999999999'], 'download'],
            [['device_limit' => '0'], 'device_limit'],
            [['status' => 'draft'], 'status'],
            [['price' => ['1']], 'price'],
        ];

        foreach ($cases as [$overrides, $field]) {
            $this->from(route('packages.create'))->post(route('packages.store'), $this->form($overrides))->assertSessionHasErrors($field);
            $this->get(route('packages.create'))->assertOk();
        }

        $this->assertSame(0, Package::query()->count());
    }

    public function test_updates_without_grace_and_fair_use_fields_keep_them_and_are_audited(): void
    {
        $package = Package::factory()->create(['grace_minutes' => 60, 'fup_limit_bytes' => 1000, 'fup_action' => 'block']);

        $this->actingAs($this->owner)->patch(route('packages.update', $package), $this->form([
            'type' => 'pppoe', 'price' => '60000', 'grace_minutes' => 5, 'fup_limit_bytes' => 1,
        ]))->assertRedirect(route('packages.index'));

        $package->refresh();
        $this->assertSame(60000, $package->price_minor);
        $this->assertSame(60, $package->grace_minutes);
        $this->assertSame(1000, $package->fup_limit_bytes);

        $log = $this->audit('package.updated');
        $this->assertSame(50000, $log->old_values['price_minor']);
        $this->assertSame(60000, $log->new_values['price_minor']);
        $this->assertArrayNotHasKey('type', $log->new_values);
    }

    public function test_type_is_locked_while_subscribers_use_the_package(): void
    {
        $package = Package::factory()->create();
        Subscriber::factory()->create(['package_id' => $package->id]);

        $this->actingAs($this->owner)->patch(route('packages.update', $package), $this->form())->assertSessionHasErrors('type');
        $this->assertSame(PackageType::Pppoe, $package->fresh()->type);
    }

    public function test_packages_can_be_limited_to_routers(): void
    {
        $other = MikrotikDevice::query()->create([
            'site_id' => $this->router->site_id, 'name' => 'Branch', 'host' => '8.8.4.4', 'ssh_port' => 22,
            'username' => 'admin', 'connection_type' => 'ssh', 'status' => 'online',
        ]);

        $this->actingAs($this->owner)->post(route('packages.store'), $this->form(['router_ids' => [$this->router->id]]))
            ->assertSessionHasNoErrors();

        $package = Package::query()->sole();
        $this->assertTrue($package->isAvailableOn($this->router));
        $this->assertFalse($package->isAvailableOn($other));
        $this->get(route('packages.index'))->assertSee('Acme Gateway');

        $edit = $this->get(route('packages.edit', $package))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/value="'.$this->router->id.'"\s+checked/', $edit);

        $this->patch(route('packages.update', $package), $this->form())->assertSessionHasNoErrors();
        $this->assertTrue($package->isAvailableOn($other));
        $this->assertSame([], $this->audit('package.updated')->new_values['router_ids']);
    }

    public function test_status_changes_and_reordering(): void
    {
        $a = Package::factory()->create(['name' => 'A']);
        $b = Package::factory()->hotspot()->create(['name' => 'B']);
        $c = Package::factory()->create(['name' => 'C']);
        $order = fn () => Package::query()->ordered()->pluck('name')->all();

        $this->actingAs($this->owner)->post(route('packages.move', $b), ['direction' => 'up'])->assertRedirect(route('packages.index'));
        $this->assertSame(['B', 'A', 'C'], $order());
        $this->assertSame('up', $this->audit('package.reordered')->context['direction']);

        $this->post(route('packages.move', $b), ['direction' => 'up'])->assertRedirect();
        $this->assertSame(['B', 'A', 'C'], $order());

        $this->post(route('packages.move', ['package' => $a, 'type' => 'pppoe']), ['direction' => 'down'])
            ->assertRedirect(route('packages.index', ['type' => 'pppoe']));
        $this->assertSame(['B', 'C', 'A'], $order());

        foreach (PackageStatus::cases() as $status) {
            $this->patch(route('packages.status', $c), ['status' => $status->value])->assertRedirect(route('packages.index'));
            $this->assertSame($status, $c->fresh()->status);
        }

        $this->assertSame('off', $this->audit('package.status_changed')->new_values['status']);
        $this->patch(route('packages.status', $c), ['status' => 'nope'])->assertSessionHasErrors('status');
    }

    public function test_archiving_soft_deletes_and_can_be_restored(): void
    {
        $package = Package::factory()->create(['name' => 'Old Plan']);
        Subscriber::factory()->create(['package_id' => $package->id]);

        $this->actingAs($this->owner)->get(route('packages.archive', $package))->assertOk()->assertSee('1 subscriber currently uses this package.');

        $this->withoutPasswordConfirmation()->delete(route('packages.destroy', $package))->assertRedirect(route('password.confirm'));
        $this->assertFalse($package->fresh()->trashed());

        $this->actingAs($this->owner)->delete(route('packages.destroy', $package))->assertRedirect(route('packages.index'));
        $this->assertSoftDeleted($package);
        $this->assertSame(1, $this->audit('package.archived')->context['subscribers']);
        $this->get(route('packages.index'))->assertSee('No packages yet');
        $this->get(route('packages.edit', $package))->assertNotFound();
        $this->get(route('packages.archived'))->assertOk()->assertSee('Old Plan');

        $this->post(route('packages.restore', $package))->assertRedirect(route('packages.index'));
        $this->assertNotSoftDeleted($package);
        $this->audit('package.restored');
        $this->post(route('packages.restore', $package))->assertNotFound();
    }

    public function test_every_route_has_a_permission_guard(): void
    {
        $routes = collect(Route::getRoutes())->filter(fn ($route) => str_starts_with((string) $route->getName(), 'packages.'));
        $this->assertCount(11, $routes);

        foreach ($routes as $route) {
            $expected = in_array($route->getName(), ['packages.index', 'packages.archived'], true) ? 'can:packages.view' : 'can:packages.manage';
            $this->assertContains($expected, $route->gatherMiddleware(), $route->getName());
        }
    }

    public function test_viewers_can_read_but_not_manage(): void
    {
        $package = Package::factory()->create(['name' => 'Visible Plan']);
        $archived = Package::factory()->create();
        $archived->delete();

        $this->get(route('packages.index'))->assertRedirect(route('login'));

        $this->actingAs($this->member($this->account, 'viewer'));
        $this->get(route('packages.index'))->assertOk()->assertSee('Visible Plan')->assertDontSee('Add package')->assertDontSee(route('packages.edit', $package));
        $this->get(route('packages.archived'))->assertOk()->assertDontSee(route('packages.restore', $archived));

        $this->get(route('packages.create'))->assertForbidden();
        $this->post(route('packages.store'), $this->form())->assertForbidden();
        $this->get(route('packages.edit', $package))->assertForbidden();
        $this->patch(route('packages.update', $package), $this->form())->assertForbidden();
        $this->patch(route('packages.status', $package), ['status' => 'off'])->assertForbidden();
        $this->post(route('packages.move', $package), ['direction' => 'up'])->assertForbidden();
        $this->get(route('packages.archive', $package))->assertForbidden();
        $this->delete(route('packages.destroy', $package))->assertForbidden();
        $this->post(route('packages.restore', $archived))->assertForbidden();

        $this->actingAs($this->member($this->account, 'mystery'))->get(route('packages.index'))->assertForbidden();
    }

    public function test_packages_and_routers_of_other_accounts_are_unreachable(): void
    {
        $tenant = app(TenantContext::class);
        $tenant->set(null);
        [, $otherAccount, , $otherRouter] = $this->monitoringAccount('Rival');
        [$foreign, $foreignArchived] = $tenant->runAs($otherAccount, function () {
            $foreign = Package::factory()->create(['name' => 'Rival Plan']);
            $archived = Package::factory()->create(['name' => 'Rival Old']);
            $archived->delete();

            return [$foreign, $archived];
        });
        $tenant->set($this->account);

        $this->actingAs($this->owner);
        $this->get(route('packages.index'))->assertOk()->assertDontSee('Rival Plan');
        $this->get(route('packages.archived'))->assertOk()->assertDontSee('Rival Old');
        $this->get(route('packages.create'))->assertDontSee('Rival Gateway');

        $this->get(route('packages.edit', $foreign))->assertNotFound();
        $this->patch(route('packages.update', $foreign), $this->form())->assertNotFound();
        $this->patch(route('packages.status', $foreign), ['status' => 'off'])->assertNotFound();
        $this->post(route('packages.move', $foreign), ['direction' => 'up'])->assertNotFound();
        $this->get(route('packages.archive', $foreign))->assertNotFound();
        $this->delete(route('packages.destroy', $foreign))->assertNotFound();
        $this->post(route('packages.restore', $foreignArchived))->assertNotFound();
        $this->get('/packages/abc/edit')->assertNotFound();

        $this->post(route('packages.store'), $this->form(['router_ids' => [$otherRouter->id]]))->assertSessionHasErrors('router_ids.0');

        $mine = Package::factory()->create();
        $this->patch(route('packages.update', $mine), $this->form(['router_ids' => [$otherRouter->id]]))->assertSessionHasErrors('router_ids.0');
        $this->assertSame(0, $mine->routers()->count());

        $tenant->runAs($otherAccount, function () use ($foreign, $foreignArchived) {
            $this->assertSame('Rival Plan', $foreign->fresh()->name);
            $this->assertSame(PackageStatus::Live, $foreign->fresh()->status);
            $this->assertTrue(Package::onlyTrashed()->whereKey($foreignArchived->id)->exists());
        });
    }

    public function test_units_round_trip_exactly(): void
    {
        foreach ([1, 999, 1500, 1_234_000, 2_500_000_000, 3_000_000_000_000, 1_000_000_001] as $bytes) {
            $unit = PackageUnits::bestUnit([$bytes], PackageUnits::DATA, 'gb');
            $this->assertSame($bytes, PackageUnits::parse(PackageUnits::toInput($bytes, $unit, PackageUnits::DATA), $unit, PackageUnits::DATA));
        }

        $this->assertSame('gb', PackageUnits::bestUnit([2_500_000_000], PackageUnits::DATA, 'mb'));
        $this->assertSame('kbps', PackageUnits::bestUnit([512, 256], PackageUnits::SPEEDS, 'mbps'));
    }
}
