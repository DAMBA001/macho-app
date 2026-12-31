<?php

namespace Tests\Feature\Vouchers;

use App\Contracts\SubscriberService;
use App\Contracts\VoucherService;
use App\Enums\PackageStatus;
use App\Enums\ServiceExtensionReason;
use App\Enums\SubscriberStatus;
use App\Enums\SubscriberType;
use App\Enums\VoucherStatus;
use App\Events\VoucherRedeemed;
use App\Models\AuditLog;
use App\Models\Package;
use App\Models\ServiceExtension;
use App\Models\Subscriber;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Services\Vouchers\VoucherManager;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class VoucherServiceTest extends TestCase
{
    use CreatesVouchers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpVouchers();
    }

    public function test_the_contract_is_bound(): void
    {
        $this->assertInstanceOf(VoucherManager::class, app(VoucherService::class));
    }

    public function test_batches_store_price_creator_and_readable_codes(): void
    {
        $owner = $this->member();
        $this->actingAs($owner);
        $expiry = CarbonImmutable::now()->addWeek()->startOfSecond();

        $batch = $this->batch(['quantity' => 250, 'length' => 10, 'prefix' => 'web', 'expiresAt' => $expiry, 'name' => 'Market']);

        $this->assertSame(1000, $batch->unit_price_minor);
        $this->assertSame('UGX', $batch->currency);
        $this->assertSame($owner->id, $batch->created_by);
        $this->assertSame('Market', $batch->name);
        $this->assertTrue($batch->expires_at->equalTo($expiry));

        $vouchers = $batch->vouchers()->get();
        $this->assertCount(250, $vouchers);
        $this->assertCount(250, $vouchers->pluck('code')->unique());

        foreach ($vouchers as $voucher) {
            $this->assertMatchesRegularExpression('/^WEB[A-HJKMNP-Z2-9]{10}$/', $voucher->code);
            $this->assertSame(VoucherStatus::Unused, $voucher->status);
            $this->assertSame($this->package->id, $voucher->package_id);
            $this->assertTrue($voucher->expires_at->equalTo($expiry));
        }

        $this->package->update(['price_minor' => 5000]);
        $this->assertSame(1000, $batch->fresh()->unit_price_minor);
    }

    public function test_numeric_codes_use_only_digits(): void
    {
        $batch = $this->batch(['numericOnly' => true, 'length' => 8]);

        foreach ($batch->vouchers()->pluck('code') as $code) {
            $this->assertMatchesRegularExpression('/^[2-9]{8}$/', $code);
        }

        $this->assertNull($batch->created_by);
        $this->assertStringStartsWith('Day Pass', $batch->name);
    }

    public function test_collisions_are_replaced(): void
    {
        config(['vouchers.alphabets.numeric' => '23456789', 'vouchers.min_code_length' => 4]);
        $first = $this->batch(['numericOnly' => true, 'length' => 4, 'quantity' => 40]);
        $second = $this->batch(['numericOnly' => true, 'length' => 4, 'quantity' => 40]);

        $this->assertSame(40, $first->vouchers()->count());
        $this->assertSame(40, $second->vouchers()->count());
        $this->assertSame(80, Voucher::query()->distinct()->count('code'));
    }

    public function test_invalid_batches_are_refused(): void
    {
        config(['vouchers.max_batch_size' => 20]);
        $other = $this->makeAccount('Other');
        $foreign = $this->as($other, fn () => Package::factory()->hotspot()->create());
        $archived = Package::factory()->hotspot()->create();
        $archived->delete();

        $cases = [
            [['quantity' => 0], 'quantity'],
            [['quantity' => 21], 'quantity'],
            [['length' => 3], 'length'],
            [['length' => 33], 'length'],
            [['length' => 30, 'prefix' => 'ABC'], 'length'],
            [['prefix' => 'A-B'], 'prefix'],
            [['prefix' => 'ABCDEFGHJ'], 'prefix'],
            [['expiresAt' => CarbonImmutable::now()->subMinute()], 'expires_at'],
            [['package' => $foreign], 'package_id'],
            [['package' => $archived], 'package_id'],
            [['package' => Package::factory()->hotspot()->off()->create()], 'package_id'],
        ];

        foreach ($cases as [$overrides, $key]) {
            try {
                $this->batch($overrides);
                $this->fail("Expected an error on {$key}.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }

        $this->assertSame(0, VoucherBatch::query()->count());

        $hidden = $this->batch(['package' => Package::factory()->hotspot()->hidden()->create(), 'length' => 28, 'prefix' => 'ABCD']);
        $this->assertSame(32, strlen($hidden->vouchers()->value('code')));
    }

    public function test_redeeming_creates_a_hotspot_subscriber_once(): void
    {
        $this->travelTo(now()->startOfMinute());
        Event::fake([VoucherRedeemed::class]);
        $router = $this->router();
        $voucher = $this->voucher();

        $subscriber = $this->service()->redeem(' '.strtolower($voucher->code).' ', null, $router, 'aa-bb-cc-dd-ee-ff');

        $this->assertSame(SubscriberType::Hotspot, $subscriber->type);
        $this->assertSame($this->package->id, $subscriber->package_id);
        $this->assertSame($router->id, $subscriber->mikrotik_device_id);
        $this->assertTrue($subscriber->expires_at->equalTo(now()->addDay()));
        $this->assertNotEmpty($subscriber->access_password);
        $this->assertStringNotContainsString(strtolower($voucher->code), strtolower($subscriber->username.$subscriber->name));

        $voucher->refresh();
        $this->assertSame(VoucherStatus::Redeemed, $voucher->status);
        $this->assertSame($subscriber->id, $voucher->subscriber_id);
        $this->assertSame('AA:BB:CC:DD:EE:FF', $voucher->redeemed_mac);

        $extension = ServiceExtension::query()->sole();
        $this->assertSame(ServiceExtensionReason::Voucher, $extension->reason);
        $this->assertSame($voucher->getMorphClass(), $extension->source_type);
        $this->assertSame($voucher->id, (int) $extension->source_id);

        Event::assertDispatchedTimes(VoucherRedeemed::class, 1);

        $this->assertRefused($voucher->code, 'already been used');
        $this->assertSame(1, Subscriber::query()->count());
        $this->assertSame(1, ServiceExtension::query()->count());
    }

    public function test_redeeming_extends_an_existing_subscriber(): void
    {
        $this->travelTo(now()->startOfMinute());
        $subscriber = Subscriber::factory()->hotspot()->create(['expires_at' => now()->addDay()]);
        $voucher = $this->voucher();

        $result = $this->service()->redeem($voucher->code, $subscriber, null, 'not-a-mac');

        $this->assertSame($subscriber->id, $result->id);
        $this->assertTrue($result->expires_at->equalTo(now()->addDays(2)));
        $this->assertNull($voucher->fresh()->redeemed_mac);
    }

    public function test_unusable_vouchers_are_refused(): void
    {
        $batch = $this->batch(['quantity' => 4]);
        [$expired, $lapsed, $void, $valid] = $batch->vouchers()->orderBy('id')->get()->all();
        $expired->update(['status' => VoucherStatus::Expired]);
        $lapsed->update(['expires_at' => now()->subSecond()]);
        $void->update(['status' => VoucherStatus::Void]);

        $this->assertRefused($expired->code, 'expired');
        $this->assertRefused($lapsed->code, 'expired');
        $this->assertRefused($void->code, 'no longer valid');
        $this->assertRefused('NOPE2345', 'not valid');
        $this->assertRefused('', 'not valid');
        $this->assertRefused("AB\0CD", 'not valid');
        $this->assertRefused("\xFF\xFE", 'not valid');

        $allowed = $this->router('Allowed');
        $blocked = $this->router('Blocked');
        $this->package->routers()->attach($allowed->id);
        $this->assertRefused($valid->code, 'cannot be used on this network', null, $blocked);
        $this->assertRefused($valid->code, 'one of the networks');
        $this->package->routers()->detach();

        $this->package->update(['status' => PackageStatus::Off]);
        $this->assertRefused($valid->code, 'no longer available');
        $this->package->update(['status' => PackageStatus::Live]);
        $this->package->delete();
        $this->assertRefused($valid->code, 'no longer available');

        $this->assertSame(VoucherStatus::Unused, $valid->fresh()->status);
        $this->assertSame(0, Subscriber::query()->count());
    }

    public function test_unsuitable_subscribers_are_refused(): void
    {
        $voucher = $this->voucher();
        $pppoe = Subscriber::factory()->create();
        $blocked = Subscriber::factory()->hotspot()->create(['status' => SubscriberStatus::Blocked]);
        $deleted = Subscriber::factory()->hotspot()->create();
        $deleted->delete();

        $this->assertRefused($voucher->code, 'different type of service', $pppoe);
        $this->assertRefused($voucher->code, 'blocked', $blocked);
        $this->assertRefused($voucher->code, 'cannot be used on this account', $deleted);

        $pppoeVoucher = $this->voucher($this->batch(['package' => Package::factory()->create()]));
        $this->assertRefused($pppoeVoucher->code, 'existing account');
        $this->assertSame($pppoe->id, $this->service()->redeem($pppoeVoucher->code, $pppoe)->id);
    }

    public function test_redemption_stays_inside_the_account(): void
    {
        $voucher = $this->voucher();
        $other = $this->makeAccount('Other');
        $foreignSubscriber = $this->as($other, fn () => Subscriber::factory()->hotspot()->create());
        $foreignRouter = $this->as($other, fn () => $this->router('Foreign'));

        $this->as($other, fn () => $this->assertRefused($voucher->code, 'not valid'));
        $this->assertRefused($voucher->code, 'cannot be used on this account', $foreignSubscriber);
        $this->assertRefused($voucher->code, 'cannot be used on this network', null, $foreignRouter);

        app(TenantContext::class)->set(null);
        $this->assertRefused($voucher->code, 'not valid');
    }

    public function test_subscriber_failures_roll_back_and_report_on_code(): void
    {
        $voucher = $this->voucher();
        $real = app(SubscriberService::class);

        $mock = $this->mock(SubscriberService::class);
        $mock->shouldReceive('create')->andReturnUsing(fn (array $attributes) => $real->create($attributes));
        $mock->shouldReceive('renew')->once()->andThrow(ValidationException::withMessages(['package_id' => 'Renewal refused.']));
        $this->assertRefused($voucher->code, 'Renewal refused.');

        $mock->shouldReceive('renew')->once()->andThrow(new RuntimeException('boom '.$voucher->code));
        Log::spy();
        $this->assertRefused($voucher->code, 'could not be redeemed');
        Log::shouldHaveReceived('error')->once()->withArgs(fn ($message, $context) => ! str_contains(json_encode([$message, $context]), $voucher->code));

        $this->assertSame(VoucherStatus::Unused, $voucher->fresh()->status);
        $this->assertSame(0, Subscriber::query()->count());
    }

    public function test_the_schedule_marks_expired_vouchers_in_every_account(): void
    {
        $mine = $this->voucher();
        $mine->update(['expires_at' => now()->subMinute()]);
        $fresh = $this->voucher();
        $used = Voucher::factory()->redeemed()->create(['expires_at' => now()->subMinute()]);
        $other = $this->makeAccount('Other');
        $theirs = $this->as($other, fn () => Voucher::factory()->create(['expires_at' => now()->subHour()]));

        app(TenantContext::class)->set(null);
        $event = collect(app(Schedule::class)->events())->firstWhere('description', 'vouchers:expire');
        $this->assertNotNull($event);
        $event->run($this->app);

        $this->as($this->account, function () use ($mine, $fresh, $used) {
            $this->assertSame(VoucherStatus::Expired, $mine->fresh()->status);
            $this->assertSame(VoucherStatus::Unused, $fresh->fresh()->status);
            $this->assertSame(VoucherStatus::Redeemed, $used->fresh()->status);
            $this->assertSame(1, AuditLog::query()->where('action', 'voucher.expired')->count());
        });
        $this->as($other, fn () => $this->assertSame(VoucherStatus::Expired, $theirs->fresh()->status));
    }

    public function test_codes_stay_out_of_audit_entries(): void
    {
        $batch = $this->batch();
        $codes = $batch->vouchers()->pluck('code');
        $this->service()->redeem($codes->first());

        $audit = AuditLog::query()->get()->toJson();
        $this->assertStringContainsString('voucher_batch.created', $audit);
        $this->assertStringContainsString('voucher.redeemed', $audit);

        foreach ($codes as $code) {
            $this->assertStringNotContainsString($code, $audit);
        }

        $this->assertArrayNotHasKey('code', $batch->vouchers()->first()->toArray());
    }

    private function assertRefused(string $code, string $message, ?Subscriber $subscriber = null, $router = null): void
    {
        try {
            $this->service()->redeem($code, $subscriber, $router);
            $this->fail('Expected the voucher to be refused.');
        } catch (ValidationException $e) {
            $this->assertSame(['code'], array_keys($e->errors()));
            $this->assertStringContainsString($message, $e->errors()['code'][0]);
        }
    }
}
