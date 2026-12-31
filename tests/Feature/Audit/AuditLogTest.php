<?php

namespace Tests\Feature\Audit;

use App\Enums\AuditSource;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Package;
use App\Models\Subscriber;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    private Account $account;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = $this->account('Acme');
        $this->owner = $this->member($this->account);
        app(TenantContext::class)->set($this->account);
    }

    private function account(string $name): Account
    {
        return app(TenantContext::class)->acrossAccounts(fn () => Account::query()->create(['company_name' => $name, 'timezone' => 'Africa/Kampala']));
    }

    private function member(Account $account, string $role = 'owner'): User
    {
        return User::factory()->create(['account_id' => $account->id, 'role' => $role]);
    }

    private function entry(array $attributes = [], ?Account $account = null): AuditLog
    {
        $at = $attributes['at'] ?? now();
        unset($attributes['at']);

        return app(TenantContext::class)->runAs($account ?? $this->account, function () use ($attributes, $at) {
            $log = new AuditLog($attributes + ['action' => 'subscriber.updated', 'source' => AuditSource::User, 'user_id' => $this->owner->id]);
            $log->created_at = $at;
            $log->save();

            return $log;
        });
    }

    private function ids(array $filters): array
    {
        return $this->get(route('audit.index', $filters))->assertOk()->viewData('entries')->getCollection()->pluck('id')->all();
    }

    public function test_entries_are_listed_and_filtered(): void
    {
        $admin = $this->member($this->account, 'admin');

        $first = $this->entry(['at' => CarbonImmutable::parse('2027-01-10 08:00', 'UTC'), 'subject_type' => Subscriber::class, 'subject_id' => 1]);
        $second = $this->entry(['at' => CarbonImmutable::parse('2027-01-11 08:00', 'UTC'), 'action' => 'package.created', 'user_id' => $admin->id, 'subject_type' => Package::class, 'subject_id' => 2]);
        // 22:00 UTC on the 11th is 01:00 on the 12th in Kampala.
        $third = $this->entry(['at' => CarbonImmutable::parse('2027-01-11 22:00', 'UTC'), 'action' => 'voucher.expired', 'user_id' => null, 'source' => AuditSource::System]);

        $this->actingAs($this->owner);
        $this->get(route('audit.index'))->assertOk()->assertSee('Subscriber updated')->assertSee('Package #2')->assertSee('12 Jan 2027, 01:00:00');

        $this->assertSame([$third->id, $second->id, $first->id], $this->ids([]));
        $this->assertSame([$second->id], $this->ids(['action' => 'package.created']));
        $this->assertSame([$first->id], $this->ids(['record_type' => Subscriber::class]));
        $this->assertSame([$second->id], $this->ids(['user_id' => $admin->id]));
        $this->assertSame([$third->id], $this->ids(['source' => 'system']));
        $this->assertSame([$second->id], $this->ids(['from' => '2027-01-11', 'to' => '2027-01-11']));
        $this->assertSame([$third->id], $this->ids(['from' => '2027-01-12']));
        $this->assertSame([$first->id], $this->ids(['to' => '2027-01-10']));
        $this->assertSame([$first->id], $this->ids(['from' => '', 'to' => '2027-01-10']));

        $this->get(route('audit.index', ['source' => 'ai']))->assertOk()->assertSee('No matching entries');
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $this->actingAs($this->owner);

        $this->get(route('audit.index', ['source' => 'robot']))->assertSessionHasErrors('source');
        $this->get(route('audit.index', ['from' => '2027-01-12', 'to' => '2027-01-11']))->assertSessionHasErrors('to');
        $this->get(route('audit.index', ['action' => ['x']]))->assertSessionHasErrors('action');
    }

    public function test_an_entry_shows_old_and_new_values_without_secrets(): void
    {
        $subscriber = Subscriber::factory()->create();
        $entry = $this->entry([
            'subject_type' => Subscriber::class,
            'subject_id' => $subscriber->id,
            'old_values' => ['name' => 'Before Name', 'expires_at' => '2027-01-10T09:00:00+00:00', 'access_password' => 'leaked-pass'],
            'new_values' => ['name' => '<script>x</script>', 'expires_at' => '2027-01-11T09:00:00+00:00', 'settings' => ['api_key' => 'leaked-key', 'on' => true]],
            'context' => ['note' => 'Customer request', 'voucher_code' => 'LEAKEDCODE'],
            'ip_address' => '203.0.113.7',
        ]);

        $this->actingAs($this->owner);
        $this->get(route('audit.index'))->assertOk()->assertSee('Before Name')->assertDontSee('leaked-pass')->assertDontSee('leaked-key');

        $this->get(route('audit.show', [$entry->id, 'source' => 'user']))->assertOk()
            ->assertSee('Old value')->assertSee('New value')
            ->assertSee('Before Name')
            ->assertSee('&lt;script&gt;x&lt;/script&gt;', false)
            ->assertSee('10 Jan 2027, 12:00')->assertSee('11 Jan 2027, 12:00')
            ->assertSee('Customer request')->assertSee('203.0.113.7')
            ->assertSee('[redacted]')
            ->assertDontSee('leaked-pass')->assertDontSee('leaked-key')->assertDontSee('LEAKEDCODE')
            ->assertSee(route('subscribers.show', $subscriber))
            ->assertSee(route('audit.index', ['source' => 'user']));
    }

    public function test_entries_without_values_render(): void
    {
        $entry = $this->entry(['action' => 'auth.login', 'subject_type' => 'Unknown\\Thing', 'subject_id' => 4]);

        $this->actingAs($this->owner)->get(route('audit.show', $entry->id))->assertOk()
            ->assertSee('No values recorded')->assertSee('Thing #4');
    }

    public function test_the_audit_log_needs_permission(): void
    {
        $entry = $this->entry();

        $this->get(route('audit.index'))->assertRedirect(route('login'));

        $this->actingAs($this->member($this->account, 'support'));
        $this->get(route('audit.index'))->assertForbidden();
        $this->get(route('audit.show', $entry->id))->assertForbidden();

        $this->actingAs($this->member($this->account, 'finance'))->get(route('audit.index'))->assertOk();
    }

    public function test_other_accounts_are_isolated(): void
    {
        $other = $this->account('Rival');
        $stranger = $this->member($other);
        $foreign = $this->entry(['action' => 'rival.secret_action', 'user_id' => $stranger->id], $other);

        $this->actingAs($this->owner);
        $this->get(route('audit.index'))->assertOk()->assertSee('No activity yet')
            ->assertDontSee('rival.secret_action')->assertDontSee($stranger->name);
        $this->get(route('audit.show', $foreign->id))->assertNotFound();
        $this->get(route('audit.index', ['user_id' => $stranger->id]))->assertSessionHasErrors('user_id');
    }
}
