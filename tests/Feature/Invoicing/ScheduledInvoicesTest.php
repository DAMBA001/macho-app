<?php

namespace Tests\Feature\Invoicing;

use App\Enums\InvoiceStatus;
use App\Enums\SubscriberStatus;
use App\Models\Invoice;
use App\Models\Package;
use App\Models\Subscriber;
use App\Services\Invoicing\InvoicingSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduledInvoicesTest extends TestCase
{
    use CreatesInvoices, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoicing();
        $this->travelTo(now()->startOfMinute());
    }

    private function runSchedule(string $name): void
    {
        $event = collect(app(Schedule::class)->events())->firstWhere('description', $name);
        $this->assertNotNull($event);
        $this->assertTrue($event->withoutOverlapping);

        $this->useTenant(null);
        $event->run($this->app);
        $this->useTenant($this->account);
    }

    public function test_renewal_invoices_are_issued_ahead_of_expiry(): void
    {
        $soon = $this->subscriber(['expires_at' => now()->addDays(3)]);
        $this->subscriber(['expires_at' => now()->addDays(20)]);
        $this->subscriber(['expires_at' => now()->subDay()]);
        $this->subscriber(['expires_at' => now()->addDays(2), 'status' => SubscriberStatus::Paused]);
        Subscriber::factory()->hotspot()->create(['expires_at' => now()->addDays(2)]);
        $this->subscriber(['expires_at' => now()->addDays(2), 'package_id' => Package::factory()->off()->create()->id]);
        $this->subscriber(['expires_at' => now()->addDays(2), 'package_id' => Package::factory()->create(['price_minor' => 0])->id]);
        $archived = Package::factory()->create();
        $this->subscriber(['expires_at' => now()->addDays(2), 'package_id' => $archived->id]);
        $archived->delete();

        $other = $this->makeAccount('Other');
        $foreign = $this->subscriber(['expires_at' => now()->addDay()], $other);

        $this->runSchedule('invoicing:generate-renewals');
        $this->runSchedule('invoicing:generate-renewals');

        $invoice = Invoice::query()->sole();
        $this->assertSame($soon->id, $invoice->subscriber_id);
        $this->assertTrue($invoice->renews_service);
        $this->assertSame($foreign->id, $this->as($other, fn () => Invoice::query()->sole()->subscriber_id));

        $this->invoices()->cancel($invoice);
        $this->runSchedule('invoicing:generate-renewals');
        $this->assertSame(1, Invoice::query()->count());
    }

    public function test_recurring_invoices_follow_workspace_settings(): void
    {
        $this->subscriber(['expires_at' => now()->addDays(8)]);
        app(InvoicingSettings::class)->save(['recurring_enabled' => false, 'recurring_lead_days' => 10]);

        $this->runSchedule('invoicing:generate-renewals');
        $this->assertSame(0, Invoice::query()->count());

        app(InvoicingSettings::class)->save(['recurring_enabled' => true]);
        $this->runSchedule('invoicing:generate-renewals');
        $this->assertSame(1, Invoice::query()->count());
    }

    public function test_unpaid_invoices_past_due_become_overdue(): void
    {
        $pending = $this->invoice();
        $partial = $this->invoice();
        $this->pay($partial, 1000);
        $paid = $this->invoice();
        $this->pay($paid, 50000);
        $cancelled = $this->invoice();
        $this->invoices()->cancel($cancelled);

        $this->travel(8)->days();
        $current = $this->invoice();

        $this->runSchedule('invoicing:mark-overdue');

        $this->assertSame(InvoiceStatus::Overdue, $pending->fresh()->status);
        $this->assertSame(InvoiceStatus::Overdue, $partial->fresh()->status);
        $this->assertSame(InvoiceStatus::Paid, $paid->fresh()->status);
        $this->assertSame(InvoiceStatus::Cancelled, $cancelled->fresh()->status);
        $this->assertSame(InvoiceStatus::Pending, $current->fresh()->status);
        $this->assertSame(2, $this->audited('invoice.overdue'));
    }
}
