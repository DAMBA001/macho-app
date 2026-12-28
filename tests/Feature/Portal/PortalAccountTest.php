<?php

namespace Tests\Feature\Portal;

use App\Contracts\InvoiceService;
use App\Contracts\SubscriberService;
use App\Data\InvoiceLine;
use App\Enums\AuditSource;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\Subscribers\SubscriberActionException;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class PortalAccountTest extends TestCase
{
    use BuildsPortal, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    public function test_home_shows_connection_package_expiry_usage_and_payments(): void
    {
        $router = $this->router();
        $other = $this->customer();
        $this->networkSession($other, $router);
        $this->as($this->account, function () use ($other) {
            $this->subscriber->forceFill(['data_used_bytes' => 2_500_000_000, 'expires_at' => '2030-01-15 09:00:00'])->save();
            Payment::factory()->confirmed()->create(['subscriber_id' => $this->subscriber->id, 'amount_minor' => 12345]);
            Payment::factory()->confirmed()->create(['subscriber_id' => $other->id, 'amount_minor' => 67890]);
        });
        $this->signIn();

        $this->get($this->url())->assertOk()
            ->assertSee('Not connected')
            ->assertSee('Home 10')
            ->assertSee('15 Jan 2030, 12:00')
            ->assertSee('2.5 GB')
            ->assertSee('UGX 12,345')
            ->assertDontSee('UGX 67,890')
            ->assertSee('Renew for UGX 50,000');

        $session = $this->networkSession($this->subscriber, $router);
        $this->get($this->url())->assertSee('data-connection="online"', false);

        $this->as($this->account, fn () => $session->forceFill(['stopped_at' => now()])->save());
        $this->get($this->url())->assertSee('data-connection="offline"', false);
    }

    public function test_home_renders_without_a_package_or_payments(): void
    {
        $this->as($this->account, fn () => $this->subscriber->forceFill(['package_id' => null, 'expires_at' => null])->save());
        $this->signIn();

        $this->get($this->url())->assertOk()->assertSee('No package')->assertSee('No expiry')->assertSee('No payments yet.');
        $this->get($this->url('renew'))->assertOk()->assertSee('cannot be renewed online');
    }

    public function test_usage_lists_only_the_subscribers_sessions(): void
    {
        $this->signIn();
        $this->get($this->url('usage'))->assertOk()->assertSee('No sessions yet.');

        $router = $this->router();
        $this->networkSession($this->subscriber, $router, ['stopped_at' => now()]);
        $this->networkSession($this->customer(), $router, ['download_bytes' => 9_000_000_000, 'upload_bytes' => 0]);

        $this->get($this->url('usage'))->assertOk()->assertSee('500 MB')->assertSee('400 MB')->assertDontSee('9 GB');
    }

    public function test_billing_lists_invoices_and_confirmed_receipts_with_pdfs(): void
    {
        $this->signIn();
        $this->get($this->url('billing'))->assertOk()->assertSee('No invoices yet.')->assertSee('No receipts yet.');

        [$invoice, $paid, $failed] = $this->as($this->account, fn () => [
            app(InvoiceService::class)->create($this->subscriber, [new InvoiceLine('Router rental', new Money(8000, 'UGX'))], now()->addDays(2)),
            Payment::factory()->confirmed()->create(['subscriber_id' => $this->subscriber->id, 'receipt_number' => 'RCT-1', 'amount_minor' => 7000]),
            Payment::factory()->failed()->create(['subscriber_id' => $this->subscriber->id, 'amount_minor' => 6000]),
        ]);

        $this->get($this->url('billing'))->assertOk()
            ->assertSee($invoice->number)->assertSee('UGX 7,000')->assertDontSee('UGX 6,000');

        $this->get($this->url('receipts.show', ['payment' => $paid->id]))->assertOk()->assertSee('RCT-1');
        $this->get($this->url('receipts.show', ['payment' => $failed->id]))->assertNotFound();
        $this->get($this->url('receipts.pdf', ['payment' => $failed->id]))->assertNotFound();

        foreach ([$this->url('invoices.pdf', ['invoice' => $invoice->id]), $this->url('receipts.pdf', ['payment' => $paid->id])] as $pdf) {
            $response = $this->get($pdf)->assertOk();
            $this->assertStringStartsWith('%PDF', $response->getContent());
        }
    }

    public function test_billing_is_paginated(): void
    {
        config(['portal.per_page' => 2]);
        $this->as($this->account, fn () => Invoice::factory()->count(3)->create(['subscriber_id' => $this->subscriber->id]));
        $this->signIn();

        $this->get($this->url('billing'))->assertOk()->assertSee('Older');
        $this->get($this->url('billing', ['invoices' => 2]))->assertOk()->assertSee('Newer');
        $this->get($this->url('billing', ['invoices' => ['x']]))->assertOk();
    }

    public function test_profile_updates_only_name_email_and_address(): void
    {
        $this->signIn();
        $this->get($this->url('profile'))->assertOk()->assertSee('+256700123456')->assertDontSee('name="phone"', false);

        $this->patch($this->url('profile.update'), [
            'name' => 'Alice N.',
            'email' => 'alice@example.com',
            'address' => 'Kampala',
            'phone' => '+256700999999',
            'username' => 'hacker',
            'access_password' => 'new-password',
            'discount_type' => 'percent',
            'discount_value' => 10000,
        ])->assertRedirect($this->url('profile'))->assertSessionHasNoErrors();

        $fresh = $this->as($this->account, fn () => $this->subscriber->fresh());
        $this->assertSame('Alice N.', $fresh->name);
        $this->assertSame('alice@example.com', $fresh->email);
        $this->assertSame('Kampala', $fresh->address);
        $this->assertSame('+256700123456', $fresh->phone);
        $this->assertSame('alice', $fresh->username);
        $this->assertSame('secret-pass', $fresh->access_password);
        $this->assertNull($fresh->discount_type);

        $log = $this->as($this->account, fn () => AuditLog::query()->where('action', 'portal.profile.updated')->sole());
        $this->assertSame(AuditSource::Portal, $log->source);

        $this->patch($this->url('profile.update'), ['name' => 'Alice N.', 'email' => '', 'address' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->as($this->account, fn () => $this->subscriber->fresh())->email);
    }

    public function test_profile_errors_are_shown(): void
    {
        $this->signIn();

        $this->patch($this->url('profile.update'), ['name' => '', 'email' => 'nope'])->assertSessionHasErrors(['name', 'email']);
        $this->followingRedirects()->patch($this->url('profile.update'), ['name' => ['x'], 'email' => ['y']])->assertOk();

        $mock = Mockery::mock(SubscriberService::class);
        $mock->shouldReceive('update')->andThrow(new SubscriberActionException('Profile is locked.'));
        $this->app->instance(SubscriberService::class, $mock);

        $this->patch($this->url('profile.update'), ['name' => 'Alice'])->assertSessionHasErrors(['profile' => 'Profile is locked.']);
    }
}
