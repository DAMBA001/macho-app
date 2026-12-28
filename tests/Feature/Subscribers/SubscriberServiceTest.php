<?php

namespace Tests\Feature\Subscribers;

use App\Contracts\SubscriberService;
use App\Enums\DurationUnit;
use App\Enums\PackageStatus;
use App\Enums\ServiceExtensionReason;
use App\Enums\SubscriberStatus;
use App\Enums\SubscriberType;
use App\Events\SubscriberAccessChanged;
use App\Events\SubscriberCreated;
use App\Events\SubscriberRenewed;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Package;
use App\Models\Payment;
use App\Models\ServiceExtension;
use App\Models\Subscriber;
use App\Services\Subscribers\SubscriberActionException;
use App\Services\Subscribers\SubscriberManager;
use App\Tenancy\MissingTenantException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class SubscriberServiceTest extends TestCase
{
    use CreatesSubscriberAccount, RefreshDatabase;

    private Account $account;

    private SubscriberService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = $this->account();
        $this->useTenant($this->account);
        $this->service = app(SubscriberService::class);
        $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00:00', 'UTC'));
    }

    public function test_the_contract_is_bound(): void
    {
        $this->assertInstanceOf(SubscriberManager::class, $this->service);
    }

    public function test_create_assigns_account_numbers_and_dispatches_an_event(): void
    {
        Event::fake([SubscriberCreated::class]);
        $package = Package::factory()->create();

        $first = $this->service->create([
            'type' => SubscriberType::Pppoe,
            'name' => 'Ann',
            'phone' => '0772 123 456',
            'package_id' => $package->id,
        ]);
        $second = $this->service->create(['type' => 'hotspot', 'name' => 'Ben', 'username' => 'ben']);

        $this->assertSame('SUB-000001', $first->account_number);
        $this->assertSame('SUB-000002', $second->account_number);
        $this->assertSame('sub000001', $first->username);
        $this->assertSame('+256772123456', $first->phone);
        $this->assertSame(10, strlen($first->access_password));
        $this->assertFalse($first->hasAccess());
        Event::assertDispatchedTimes(SubscriberCreated::class, 2);
        $this->assertSame(2, AuditLog::query()->where('action', 'subscriber.created')->count());
    }

    public function test_create_accepts_an_explicit_expiry_and_stores_utc(): void
    {
        $expiry = CarbonImmutable::parse('2027-02-01 12:00:00', 'Africa/Kampala');
        $subscriber = $this->service->create(['type' => 'pppoe', 'name' => 'Ann', 'expires_at' => $expiry]);
        $unlimited = $this->service->create(['type' => 'pppoe', 'name' => 'Ben', 'expires_at' => null]);

        $this->assertSame('2027-02-01 09:00:00', $subscriber->fresh()->expires_at->utc()->toDateTimeString());
        $this->assertNull($unlimited->fresh()->expires_at);
    }

    public function test_usernames_are_unique_per_account_including_deleted_subscribers(): void
    {
        $subscriber = $this->service->create(['type' => 'pppoe', 'name' => 'Ann', 'username' => 'ann']);
        $this->service->delete($subscriber);

        try {
            $this->service->create(['type' => 'pppoe', 'name' => 'Other', 'username' => 'ANN']);
            $this->fail('Duplicate username was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('username', $e->errors());
        }

        $this->useTenant($this->account('Other ISP'));
        $this->assertSame('ann', $this->service->create(['type' => 'pppoe', 'name' => 'Ann', 'username' => 'ann'])->username);
    }

    public function test_package_assignment_checks_type_status_and_router(): void
    {
        $router = $this->router($this->account);
        $other = $this->router($this->account, 'Second');
        $limited = Package::factory()->create();
        $limited->routers()->attach($other->id);
        $hotspot = Package::factory()->hotspot()->create();
        $off = Package::factory()->create(['status' => PackageStatus::Off]);

        foreach ([[$limited, $router->id], [$limited, null], [$hotspot, null], [$off, null]] as [$package, $routerId]) {
            try {
                $this->service->create(['type' => 'pppoe', 'name' => 'Ann', 'package_id' => $package->id, 'mikrotik_device_id' => $routerId]);
                $this->fail("Package {$package->name} was accepted.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('package_id', $e->errors());
            }
        }

        $subscriber = $this->service->create(['type' => 'pppoe', 'name' => 'Ann', 'package_id' => $limited->id, 'mikrotik_device_id' => $other->id]);
        $this->assertSame($other->site_id, $subscriber->site_id);
    }

    public function test_update_audits_changes_and_reports_access_changes(): void
    {
        $subscriber = Subscriber::factory()->create();
        Event::fake([SubscriberAccessChanged::class]);

        $updated = $this->service->update($subscriber, ['name' => 'Renamed']);
        $this->assertSame('Renamed', $updated->name);
        Event::assertNotDispatched(SubscriberAccessChanged::class);

        $this->service->update($subscriber, ['access_password' => 'new-secret']);
        Event::assertDispatchedTimes(SubscriberAccessChanged::class, 1);
        $this->assertSame('new-secret', $subscriber->fresh()->access_password);

        $log = AuditLog::query()->where('action', 'subscriber.updated')->latest('id')->first();
        $this->assertSame('[redacted]', $log->new_values['access_password']);
    }

    public function test_update_keeps_an_archived_package_when_the_assignment_is_unchanged(): void
    {
        $subscriber = Subscriber::factory()->create();
        $subscriber->package->delete();

        $this->service->update($subscriber, ['name' => 'Kept', 'package_id' => $subscriber->package_id, 'type' => 'pppoe']);

        $this->assertSame('Kept', $subscriber->fresh()->name);
    }

    public function test_update_refuses_lifecycle_fields(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->update(Subscriber::factory()->create(), ['expires_at' => now()->addYear()]);
    }

    public function test_renew_extends_from_the_later_of_now_and_expiry(): void
    {
        Event::fake([SubscriberRenewed::class, SubscriberAccessChanged::class]);
        $package = Package::factory()->create(['duration_value' => 30, 'duration_unit' => DurationUnit::Day]);
        $active = Subscriber::factory()->create(['package_id' => $package->id, 'expires_at' => now()->addDays(5)]);
        $expired = Subscriber::factory()->expired()->create(['package_id' => $package->id]);

        $extension = $this->service->renew($active, $package, ServiceExtensionReason::Payment);
        $this->service->renew($expired, $package, ServiceExtensionReason::Payment);

        $this->assertTrue($active->expires_at->equalTo(now()->addDays(35)));
        $this->assertTrue($extension->previous_expires_at->equalTo(now()->addDays(5)));
        $this->assertTrue($expired->fresh()->expires_at->equalTo(now()->addDays(30)));
        Event::assertDispatchedTimes(SubscriberRenewed::class, 2);
        Event::assertDispatchedTimes(SubscriberAccessChanged::class, 2);
    }

    public function test_renew_computes_calendar_months_in_the_account_timezone(): void
    {
        // 1 March 01:00 in Kampala is still 28 February in UTC.
        $this->travelTo(CarbonImmutable::parse('2027-02-28 22:00:00', 'UTC'));
        $package = Package::factory()->create(['duration_value' => 1, 'duration_unit' => DurationUnit::Month]);
        $subscriber = Subscriber::factory()->expired()->create(['package_id' => $package->id]);

        $this->service->renew($subscriber, $package, ServiceExtensionReason::Payment);

        $this->assertSame('2027-03-31 22:00:00', $subscriber->fresh()->expires_at->utc()->toDateTimeString());
    }

    public function test_renew_is_idempotent_per_source(): void
    {
        Event::fake([SubscriberRenewed::class]);
        $subscriber = Subscriber::factory()->create();
        $payment = Payment::factory()->confirmed()->create(['subscriber_id' => $subscriber->id]);
        $stale = Subscriber::query()->find($subscriber->id);

        $first = $this->service->renew($subscriber, $subscriber->package, ServiceExtensionReason::Payment, $payment);
        $second = $this->service->renew($stale, $subscriber->package, ServiceExtensionReason::Payment, $payment);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, ServiceExtension::query()->count());
        $this->assertTrue($stale->expires_at->equalTo($first->new_expires_at));
        Event::assertDispatchedTimes(SubscriberRenewed::class, 1);

        $other = Subscriber::factory()->create();
        $this->expectException(SubscriberActionException::class);
        $this->service->renew($other, $other->package, ServiceExtensionReason::Payment, $payment);
    }

    public function test_renew_reads_the_locked_row_and_rolls_back_with_its_caller(): void
    {
        $package = Package::factory()->create(['duration_value' => 1, 'duration_unit' => DurationUnit::Day]);
        $subscriber = Subscriber::factory()->create(['package_id' => $package->id, 'expires_at' => now()->addDay()]);
        $stale = Subscriber::query()->find($subscriber->id);

        $this->service->renew($subscriber, $package, ServiceExtensionReason::Manual);
        $this->service->renew($stale, $package, ServiceExtensionReason::Manual);
        $this->assertTrue($stale->expires_at->equalTo(now()->addDays(3)));

        Event::fake([SubscriberRenewed::class]);

        try {
            DB::transaction(function () use ($subscriber, $package) {
                $this->service->renew($subscriber, $package, ServiceExtensionReason::Manual);
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(2, ServiceExtension::query()->count());
        $this->assertTrue($subscriber->fresh()->expires_at->equalTo(now()->addDays(3)));
        Event::assertNotDispatched(SubscriberRenewed::class);
    }

    public function test_change_expiry_requires_a_reason(): void
    {
        $subscriber = Subscriber::factory()->create();

        try {
            $this->service->changeExpiry($subscriber, now()->addDay(), '  ');
            $this->fail('An empty reason was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('note', $e->errors());
        }

        $extension = $this->service->changeExpiry($subscriber, null, 'Staff account');
        $this->assertSame(ServiceExtensionReason::Manual, $extension->reason);
        $this->assertNull($subscriber->fresh()->expires_at);
    }

    public function test_compensate_adds_minutes(): void
    {
        $subscriber = Subscriber::factory()->expired()->create();

        $extension = $this->service->compensate($subscriber, 90, 'Outage');

        $this->assertSame(ServiceExtensionReason::Compensation, $extension->reason);
        $this->assertTrue($subscriber->expires_at->equalTo(now()->addMinutes(90)));

        $this->expectException(ValidationException::class);
        $this->service->compensate($subscriber, 0, 'Nothing');
    }

    public function test_pause_and_resume_preserve_remaining_time(): void
    {
        $subscriber = Subscriber::factory()->create(['expires_at' => now()->addDays(10)]);
        Event::fake([SubscriberAccessChanged::class]);

        $this->service->pause($subscriber, now()->addDays(5));
        $this->assertSame(SubscriberStatus::Paused, $subscriber->status);
        $this->assertFalse($subscriber->hasAccess());

        $this->travel(2)->days();
        $this->service->resume($subscriber);

        $this->assertSame(SubscriberStatus::Active, $subscriber->status);
        $this->assertNull($subscriber->paused_at);
        $this->assertTrue($subscriber->expires_at->equalTo(now()->addDays(10)));
        Event::assertDispatchedTimes(SubscriberAccessChanged::class, 2);
    }

    public function test_block_and_unblock(): void
    {
        $subscriber = Subscriber::factory()->create();

        $this->service->block($subscriber, 'Unpaid balance');
        $this->assertSame(SubscriberStatus::Blocked, $subscriber->status);
        $this->assertSame('Unpaid balance', $subscriber->block_reason);

        $this->service->unblock($subscriber);
        $this->assertSame(SubscriberStatus::Active, $subscriber->status);
        $this->assertNull($subscriber->block_reason);

        $this->expectException(SubscriberActionException::class);
        $this->service->unblock($subscriber);
    }

    public function test_delete_is_soft_and_keeps_history(): void
    {
        $subscriber = Subscriber::factory()->create();
        $this->service->changeExpiry($subscriber, now()->addDay(), 'Setup');
        Event::fake([SubscriberAccessChanged::class]);

        $this->service->delete($subscriber);

        $this->assertTrue($subscriber->trashed());
        $this->assertFalse($subscriber->hasAccess());
        $this->assertSame(1, ServiceExtension::query()->count());
        Event::assertDispatched(SubscriberAccessChanged::class);
        $this->assertTrue(AuditLog::query()->where('action', 'subscriber.deleted')->exists());
    }

    public function test_the_service_refuses_records_of_another_account(): void
    {
        $subscriber = Subscriber::factory()->create();
        $package = $subscriber->package;

        $this->useTenant($this->account('Other ISP'));
        $mine = Subscriber::factory()->create();

        foreach ([
            fn () => $this->service->pause($subscriber),
            fn () => $this->service->renew($mine, $package, ServiceExtensionReason::Payment),
        ] as $action) {
            try {
                $action();
                $this->fail('A foreign record was accepted.');
            } catch (ModelNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(ValidationException::class);
        $this->service->create(['type' => 'pppoe', 'name' => 'Ann', 'package_id' => $package->id]);
    }

    public function test_the_service_needs_an_active_account(): void
    {
        $this->useTenant(null);

        $this->expectException(MissingTenantException::class);
        $this->service->create(['type' => 'pppoe', 'name' => 'Ann']);
    }
}
