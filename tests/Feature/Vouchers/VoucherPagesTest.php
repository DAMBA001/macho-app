<?php

namespace Tests\Feature\Vouchers;

use App\Enums\MessageEvent;
use App\Enums\MessageStatus;
use App\Enums\Permission;
use App\Enums\VoucherStatus;
use App\Models\AuditLog;
use App\Models\Message;
use App\Models\Package;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class VoucherPagesTest extends TestCase
{
    use CreatesVouchers, RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpVouchers();
        $this->owner = $this->member();
    }

    private function form(array $overrides = []): array
    {
        return $overrides + [
            'package_id' => $this->package->id,
            'name' => 'Kampala stall',
            'quantity' => 5,
            'code_type' => 'alphanumeric',
            'length' => 8,
            'prefix' => 'kla',
            'submission_token' => (string) Str::uuid(),
        ];
    }

    public function test_every_route_has_a_permission(): void
    {
        $routes = collect(Route::getRoutes())->filter(fn ($route) => str_starts_with((string) $route->getName(), 'vouchers.'));
        $this->assertCount(12, $routes);

        foreach ($routes as $route) {
            $this->assertTrue(collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'can:vouchers.')), $route->getName());
        }

        foreach (['vouchers.destroy', 'vouchers.batches.destroy'] as $name) {
            $this->assertContains('reconfirm', Route::getRoutes()->getByName($name)->gatherMiddleware());
        }

        foreach (['vouchers.sms.send', 'vouchers.sms.resend'] as $name) {
            $middleware = Route::getRoutes()->getByName($name)->gatherMiddleware();
            $this->assertContains('can:vouchers.manage', $middleware);
            $this->assertContains('can:messages.send', $middleware);
        }
    }

    public function test_staff_can_generate_a_batch(): void
    {
        Package::factory()->hotspot()->off()->create(['name' => 'Switched Off']);
        $this->actingAs($this->owner)->get(route('vouchers.index'))->assertOk()->assertSee('No vouchers yet');
        $this->get(route('vouchers.create'))->assertOk()->assertSee('Day Pass')->assertDontSee('Switched Off');

        $expiry = now('Africa/Kampala')->addDays(3)->startOfMinute();
        $form = $this->form(['expires_at' => $expiry->format('Y-m-d\TH:i'), 'code_type' => 'numeric']);

        $this->post(route('vouchers.store'), $form)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->post(route('vouchers.store'), $form)->assertSessionHasNoErrors();

        $batch = VoucherBatch::query()->sole();
        $this->assertSame($this->owner->id, $batch->created_by);
        $this->assertSame(1000, $batch->unit_price_minor);
        $this->assertTrue($batch->expires_at->equalTo($expiry));
        $this->assertSame(5, $batch->vouchers()->count());
        $this->assertMatchesRegularExpression('/^KLA[2-9]{8}$/', $batch->vouchers()->value('code'));

        $this->get(route('vouchers.batches.show', $batch))->assertOk()
            ->assertSee($batch->vouchers()->value('code'))
            ->assertSee($this->owner->name)
            ->assertSee(route('vouchers.batches.print', $batch));
    }

    public function test_generation_errors_are_shown(): void
    {
        $this->actingAs($this->owner);
        $this->post(route('vouchers.store'), $this->form(['quantity' => 100000]))->assertSessionHasErrors('quantity');
        $this->post(route('vouchers.store'), $this->form(['prefix' => 'no way']))->assertSessionHasErrors('prefix');
        $this->post(route('vouchers.store'), $this->form(['length' => 30]))->assertSessionHasErrors('length');
        $this->post(route('vouchers.store'), $this->form(['expires_at' => '2001-01-01T10:00']))->assertSessionHasErrors('expires_at');
        $off = Package::factory()->hotspot()->off()->create();
        $this->post(route('vouchers.store'), $this->form(['package_id' => $off->id]))->assertSessionHasErrors('package_id');
        $this->assertSame(0, VoucherBatch::query()->count());

        $this->from(route('vouchers.create'))->followingRedirects()
            ->post(route('vouchers.store'), $this->form(['length' => 30]))
            ->assertOk()->assertSee('at most 32 characters');
    }

    public function test_create_page_without_packages(): void
    {
        $this->package->delete();
        $this->actingAs($this->owner)->get(route('vouchers.create'))->assertOk()->assertSee('No packages available');
    }

    public function test_lists_filter_batches_and_vouchers(): void
    {
        $this->actingAs($this->owner);
        $first = $this->batch(['name' => 'Alpha batch', 'quantity' => 2]);
        $weekly = Package::factory()->dataBundle()->create(['name' => 'Weekly']);
        $second = $this->batch(['name' => 'Beta batch', 'package' => $weekly, 'quantity' => 1]);
        $used = $this->voucher($second);
        $this->service()->redeem($used->code);
        $alpha = $this->voucher($first);

        $this->get(route('vouchers.index'))->assertOk()->assertSee('Alpha batch')->assertSee('Beta batch')->assertSee('Value UGX 5,000');
        $this->get(route('vouchers.index', ['q' => 'alpha']))->assertSee('Alpha batch')->assertDontSee('Beta batch');
        $this->get(route('vouchers.index', ['package_id' => $weekly->id]))->assertSee('Beta batch')->assertDontSee('Alpha batch');
        $this->get(route('vouchers.index', ['created_by' => $this->owner->id]))->assertSee('Alpha batch');
        $this->get(route('vouchers.index', ['state' => 'available']))->assertSee('Alpha batch')->assertDontSee('Beta batch');
        $this->get(route('vouchers.index', ['state' => 'used_up']))->assertSee('Beta batch')->assertDontSee('Alpha batch');
        $this->get(route('vouchers.index', ['state' => 'expired']))->assertSee('No matching batches');

        $this->get(route('vouchers.codes'))->assertOk()->assertSee($alpha->code)->assertSee($used->code);
        $this->get(route('vouchers.codes', ['status' => 'redeemed']))->assertSee($used->code)->assertDontSee($alpha->code);
        $this->get(route('vouchers.codes', ['status' => 'unused']))->assertSee($alpha->code)->assertDontSee($used->code);
        $this->get(route('vouchers.codes', ['status' => 'expired']))->assertSee('No matching vouchers');
        $this->get(route('vouchers.codes', ['batch_id' => $first->id]))->assertSee($alpha->code)->assertDontSee($used->code);
        $this->get(route('vouchers.codes', ['package_id' => $weekly->id]))->assertSee($used->code)->assertDontSee($alpha->code);
        $this->get(route('vouchers.codes', ['q' => 'voucher customer']))->assertSee($used->code)->assertDontSee($alpha->code);
        $this->get(route('vouchers.batches.show', [$first, 'status' => 'redeemed']))->assertSee('No vouchers to show');

        $this->post(route('vouchers.lookup'), ['code' => strtolower($alpha->code)])->assertRedirect(route('vouchers.show', $alpha));
        $this->post(route('vouchers.lookup'), ['code' => 'MISSING2'])->assertSessionHas('error')->assertSessionMissing('_old_input');
    }

    public function test_viewers_see_masked_codes_and_cannot_manage(): void
    {
        $batch = $this->batch();
        $voucher = $this->voucher($batch);
        $support = $this->member('support');

        $this->actingAs($this->member('viewer'))->get(route('vouchers.index'))->assertForbidden();

        $this->actingAs($support);
        foreach ([route('vouchers.index'), route('vouchers.codes'), route('vouchers.batches.show', $batch), route('vouchers.show', $voucher)] as $url) {
            $this->get($url)->assertOk()
                ->assertDontSee($voucher->code)
                ->assertDontSee(route('vouchers.create'))
                ->assertDontSee(route('vouchers.batches.print', $batch))
                ->assertDontSee('Send by SMS')
                ->assertDontSee('Value UGX');
        }

        $this->get(route('vouchers.create'))->assertForbidden();
        $this->post(route('vouchers.store'), $this->form())->assertForbidden();
        $this->get(route('vouchers.batches.print', $batch))->assertForbidden();
        $this->post(route('vouchers.lookup'), ['code' => $voucher->code])->assertForbidden();
        $this->delete(route('vouchers.destroy', $voucher))->assertForbidden();
        $this->delete(route('vouchers.batches.destroy', $batch))->assertForbidden();
        $this->post(route('vouchers.sms.send', $voucher), ['phone' => '+256700123456'])->assertForbidden();
        $this->post(route('vouchers.sms.resend', [$voucher, 1]))->assertForbidden();

        $this->actingAs($this->member('finance'))->get(route('vouchers.index'))->assertOk()->assertSee('Value UGX 0');
    }

    public function test_sms_needs_messages_send(): void
    {
        $voucher = $this->voucher();
        Gate::before(fn ($user, $ability) => $ability === Permission::MessagesSend->value ? false : null);

        $this->actingAs($this->owner)->get(route('vouchers.show', $voucher))->assertOk()->assertDontSee('Send by SMS');
        $this->post(route('vouchers.sms.send', $voucher), ['phone' => '+256700123456'])->assertForbidden();
        $this->post(route('vouchers.sms.resend', [$voucher, 1]))->assertForbidden();
    }

    public function test_other_accounts_vouchers_are_hidden(): void
    {
        $other = $this->makeAccount('Other');
        $foreignUser = $this->member('owner', $other);
        [$foreignBatch, $foreign] = $this->as($other, function () {
            $batch = VoucherBatch::factory()->create(['name' => 'Foreign batch']);

            return [$batch, Voucher::factory()->create(['voucher_batch_id' => $batch->id, 'code' => 'FXRGN234'])];
        });
        $mine = $this->voucher();
        $foreignMessage = $this->as($other, fn () => Message::query()->create([
            'event' => 'voucher_issued', 'recipient' => '+256700000001', 'body' => 'x', 'dedupe_key' => 'voucher-sms:'.$mine->id.':abc',
        ]));

        $this->actingAs($this->owner);
        $this->get(route('vouchers.index'))->assertOk()->assertDontSee('Foreign batch');
        $this->get(route('vouchers.codes'))->assertOk()->assertDontSee('FXRGN234');
        $this->get(route('vouchers.batches.show', $foreignBatch))->assertNotFound();
        $this->get(route('vouchers.batches.print', $foreignBatch))->assertNotFound();
        $this->delete(route('vouchers.batches.destroy', $foreignBatch))->assertNotFound();
        $this->get(route('vouchers.show', $foreign))->assertNotFound();
        $this->delete(route('vouchers.destroy', $foreign))->assertNotFound();
        $this->post(route('vouchers.sms.send', $foreign), ['phone' => '+256700123456'])->assertNotFound();
        $this->post(route('vouchers.sms.resend', [$mine, $foreignMessage->id]))->assertNotFound();
        $this->post(route('vouchers.lookup'), ['code' => 'FXRGN234'])->assertSessionHas('error');

        $this->post(route('vouchers.store'), $this->form(['package_id' => $foreignBatch->package_id]))->assertSessionHasErrors('package_id');
        $this->get(route('vouchers.index', ['package_id' => $foreignBatch->package_id]))->assertSessionHasErrors('package_id');
        $this->get(route('vouchers.index', ['created_by' => $foreignUser->id]))->assertSessionHasErrors('created_by');
        $this->get(route('vouchers.codes', ['batch_id' => $foreignBatch->id]))->assertSessionHasErrors('batch_id');
        $this->get(route('vouchers.codes', ['batch_id' => '99999999999999999999']))->assertSessionHasErrors('batch_id');
    }

    public function test_deleting_vouchers_and_batches(): void
    {
        $batch = $this->batch(['quantity' => 2]);
        [$one, $two] = $batch->vouchers()->orderBy('id')->get()->all();

        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->delete(route('vouchers.destroy', $one))->assertRedirect(route('password.confirm'));
        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->delete(route('vouchers.batches.destroy', $batch))->assertRedirect(route('password.confirm'));
        $this->assertSame(2, Voucher::query()->count());

        $this->actingAs($this->owner)->delete(route('vouchers.destroy', $one))->assertRedirect(route('vouchers.batches.show', $batch));
        $this->assertNull(Voucher::query()->find($one->id));

        $this->service()->redeem($two->code);
        $this->delete(route('vouchers.destroy', $two))->assertSessionHasErrors('voucher');
        $this->delete(route('vouchers.batches.destroy', $batch))->assertSessionHasErrors('batch');
        $this->get(route('vouchers.batches.show', $batch))->assertDontSee('Delete batch');
        $this->get(route('vouchers.show', $two))->assertOk()->assertSee('Voucher customer')->assertDontSee('Delete voucher');

        $spare = $this->batch(['quantity' => 3]);
        $spare->vouchers()->first()->update(['status' => VoucherStatus::Expired]);
        $this->delete(route('vouchers.batches.destroy', $spare))->assertRedirect(route('vouchers.index'));
        $this->assertNull(VoucherBatch::query()->find($spare->id));
        $this->assertSame(1, Voucher::query()->count());

        $audit = AuditLog::query()->get()->toJson();
        $this->assertStringContainsString('voucher.deleted', $audit);
        $this->assertStringContainsString('voucher_batch.deleted', $audit);
        $this->assertStringNotContainsString($one->code, $audit);
    }

    public function test_sending_and_resending_a_code_by_sms(): void
    {
        $voucher = $this->voucher();
        $token = (string) Str::uuid();

        $this->actingAs($this->owner)->get(route('vouchers.show', $voucher))->assertOk()->assertSee('Send by SMS');
        $this->post(route('vouchers.sms.send', $voucher), ['phone' => 'nope'])->assertSessionHasErrors('phone');

        $this->post(route('vouchers.sms.send', $voucher), ['phone' => '0700123456', 'submission_token' => $token])->assertSessionHas('success');
        $this->post(route('vouchers.sms.send', $voucher), ['phone' => '0700123456', 'submission_token' => $token])->assertSessionHas('success');

        $message = Message::query()->sole();
        $this->assertSame(MessageEvent::VoucherIssued->value, $message->event);
        $this->assertSame('+256700123456', $message->recipient);
        $this->assertNull($message->subscriber_id);
        $this->assertSame(MessageStatus::Delivered, $message->status);
        $this->assertStringContainsString($voucher->code, $message->body);
        $this->assertStringContainsString('Day Pass', $message->body);

        $this->get(route('vouchers.show', $voucher))->assertSee('+256700123456')->assertSee('Resend');
        $this->post(route('vouchers.sms.resend', [$voucher, $message->id]), ['submission_token' => (string) Str::uuid()])->assertSessionHas('success');
        $this->assertSame(2, Message::query()->where('recipient', '+256700123456')->count());

        $another = $this->voucher();
        $this->post(route('vouchers.sms.resend', [$another, $message->id]))->assertNotFound();

        $audit = AuditLog::query()->get()->toJson();
        $this->assertSame(1, AuditLog::query()->where('action', 'voucher.sms_sent')->count());
        $this->assertStringContainsString('voucher.sms_resent', $audit);
        $this->assertStringNotContainsString($voucher->code, $audit);

        $this->service()->redeem($voucher->code);
        $this->post(route('vouchers.sms.send', $voucher), ['phone' => '+256700123456'])->assertSessionHasErrors('phone');
        $this->post(route('vouchers.sms.resend', [$voucher, $message->id]))->assertSessionHasErrors('phone');
    }

    public function test_print_layout_shows_unused_vouchers_with_branding(): void
    {
        $this->account->update(['brand_name' => 'Acme WiFi', 'brand_color' => '#123456', 'logo_path' => 'logos/acme.png', 'terms' => '<b>No sharing</b>']);
        $batch = $this->batch(['quantity' => 3]);
        [$used, $unused, $lapsed] = $batch->vouchers()->orderBy('id')->get()->all();
        $this->service()->redeem($used->code);
        $lapsed->update(['expires_at' => now()->subMinute()]);

        $response = $this->actingAs($this->owner)->get(route('vouchers.batches.print', $batch))->assertOk()
            ->assertSee($unused->code)
            ->assertDontSee($used->code)
            ->assertDontSee($lapsed->code)
            ->assertSee('Acme WiFi')
            ->assertSee('#123456', false)
            ->assertSee('/storage/logos/acme.png', false)
            ->assertSee('&lt;b&gt;No sharing&lt;/b&gt;', false)
            ->assertSee('UGX 1,000');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $unused->update(['status' => VoucherStatus::Void]);
        $this->get(route('vouchers.batches.print', $batch))->assertOk()->assertSee('no unused vouchers to print');
    }
}
