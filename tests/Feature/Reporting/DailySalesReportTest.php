<?php

namespace Tests\Feature\Reporting;

use App\Jobs\Reporting\SendDailySalesReport;
use App\Models\AuditLog;
use App\Notifications\PlatformMailNotification;
use App\Services\Reporting\DailySalesReport;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DailySalesReportTest extends TestCase
{
    use CreatesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReports();
        Notification::fake();
    }

    private function choose(array $ids, int $hour = 7): void
    {
        app(DailySalesReport::class)->update($ids, $hour);
    }

    private function runSchedule(): void
    {
        app(TenantContext::class)->set(null);
        collect(app(Schedule::class)->events())->firstWhere('description', 'reporting:daily-sales')->run($this->app);
        app(TenantContext::class)->set($this->account);
    }

    private function sentTo(): array
    {
        $sent = [];
        Notification::assertSentOnDemand(PlatformMailNotification::class, function ($notification, $channels, $notifiable) use (&$sent) {
            $sent[] = $notifiable->routes['mail'];

            return true;
        });

        return $sent;
    }

    public function test_nothing_is_sent_until_someone_is_chosen(): void
    {
        $this->sale(1000, at: now()->subDay());
        $this->runSchedule();
        SendDailySalesReport::dispatchSync($this->account->id);

        Notification::assertNothingSent();
    }

    public function test_staff_choose_recipients_and_other_settings_are_kept(): void
    {
        $this->account->update(['settings' => ['invoice_prefix' => 'INV', 'reporting' => ['daily_sales_sent_for' => '2026-12-01']]]);
        $finance = $this->member('finance');

        $this->actingAs($this->owner)->put(route('analytics.daily-sales.update'), [
            'recipient_ids' => [$finance->id, $this->owner->id], 'hour' => 8, 'from' => '2026-12-01', 'to' => '2026-12-10',
        ])->assertRedirect(route('analytics.index', ['from' => '2026-12-01', 'to' => '2026-12-10']));

        $account = $this->account->fresh();
        $this->assertSame('INV', $account->setting('invoice_prefix'));
        $this->assertSame('2026-12-01', $account->setting('reporting.daily_sales_sent_for'));
        $this->assertSame([$this->owner->id, $finance->id], $account->setting('reporting.daily_sales_recipients'));
        $this->assertSame(8, $account->setting('reporting.daily_sales_hour'));
        $this->assertSame(1, AuditLog::query()->where('action', 'reporting.daily_sales.updated')->count());

        $this->put(route('analytics.daily-sales.update'), ['hour' => 8])->assertRedirect();
        $this->assertSame([], $this->account->fresh()->setting('reporting.daily_sales_recipients'));
    }

    public function test_only_eligible_staff_of_the_account_can_be_chosen(): void
    {
        $inactive = $this->member('finance');
        $inactive->forceFill(['is_active' => false])->save();
        $foreign = $this->member('owner', $this->makeAccount('Other'));

        foreach ([$this->member('support'), $inactive, $foreign] as $user) {
            $this->actingAs($this->owner)->put(route('analytics.daily-sales.update'), ['recipient_ids' => [$user->id], 'hour' => 7])
                ->assertSessionHasErrors('recipient_ids.0');
        }

        $this->assertNull($this->account->fresh()->setting('reporting.daily_sales_recipients'));
        $this->get(route('analytics.index'))->assertDontSee($foreign->email)->assertDontSee($inactive->email);
    }

    public function test_changing_recipients_needs_permission_and_reconfirmation(): void
    {
        $this->actingAs($this->member('support'))->put(route('analytics.daily-sales.update'), ['hour' => 7])->assertForbidden();
        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->put(route('analytics.daily-sales.update'), ['recipient_ids' => [$this->owner->id], 'hour' => 7])
            ->assertRedirect(route('password.confirm'));
    }

    public function test_the_previous_day_is_sent_once_per_day(): void
    {
        $package = $this->package('Home');
        $this->sale(25000, ['package_id' => $package->id], $this->kampala('2026-12-14 00:30:00'));
        $this->sale(9000, at: $this->kampala('2026-12-13 23:30:00'));
        $this->sale(7000, at: $this->kampala('2026-12-15 00:30:00'));
        $this->choose([$this->owner->id], 8);

        $this->travelTo($this->kampala('2026-12-15 07:59:00'));
        $this->runSchedule();
        Notification::assertNothingSent();

        $this->travelTo($this->kampala('2026-12-15 08:00:00'));
        $this->runSchedule();
        $this->runSchedule();
        SendDailySalesReport::dispatchSync($this->account->id);

        $this->assertSame([$this->owner->email], $this->sentTo());
        Notification::assertSentOnDemand(PlatformMailNotification::class, function ($notification) {
            $lines = implode("\n", $notification->message->introLines);

            return str_contains($notification->message->subject, '14 Dec 2026')
                && str_contains($lines, 'Revenue: UGX 25,000')
                && str_contains($lines, 'Home UGX 25,000');
        });
        $this->assertSame('2026-12-14', $this->account->fresh()->setting('reporting.daily_sales_sent_for'));

        $this->travelTo($this->kampala('2026-12-16 08:15:00'));
        $this->runSchedule();
        $this->assertCount(2, $this->sentTo());
        $this->assertSame('2026-12-15', $this->account->fresh()->setting('reporting.daily_sales_sent_for'));
    }

    public function test_staff_who_lose_access_stop_receiving_it(): void
    {
        $finance = $this->member('finance');
        $admin = $this->member('admin');
        $this->choose([$finance->id, $admin->id, $this->owner->id]);

        $finance->update(['role' => 'viewer']);
        $admin->forceFill(['is_active' => false])->save();
        $this->runSchedule();

        $this->assertSame([$this->owner->email], $this->sentTo());
    }

    public function test_each_workspace_gets_its_own_report(): void
    {
        $other = $this->makeAccount('Other', ['timezone' => 'UTC']);
        $otherOwner = $this->member('owner', $other);
        $this->sale(44000, at: now()->subDay(), account: $other);
        $this->choose([$this->owner->id]);
        // A foreign id stored by mistake is ignored.
        $other->update(['settings' => ['reporting' => ['daily_sales_recipients' => [$otherOwner->id, $this->owner->id]]]]);

        $this->runSchedule();

        $this->assertEqualsCanonicalizing([$this->owner->email, $otherOwner->email], $this->sentTo());
        Notification::assertSentOnDemand(PlatformMailNotification::class, fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === $this->owner->email
            && str_contains(implode("\n", $notification->message->introLines), 'Revenue: UGX 0'));
    }

    public function test_due_reports_are_queued(): void
    {
        Queue::fake();
        $this->choose([$this->owner->id]);
        $this->runSchedule();

        Queue::assertPushedOn('default', SendDailySalesReport::class, fn ($job) => $job->accountId === $this->account->id);
    }
}
