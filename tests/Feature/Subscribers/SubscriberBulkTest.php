<?php

namespace Tests\Feature\Subscribers;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\ServiceExtension;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Subscribers\BulkCompensation;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class SubscriberBulkTest extends TestCase
{
    use CreatesSubscriberAccount, RefreshDatabase;

    private Account $account;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00:00', 'UTC'));
        $this->account = $this->account();
        $this->owner = $this->member($this->account);
        $this->useTenant($this->account);
    }

    private function subscriber(array $attributes = []): Subscriber
    {
        $this->useTenant($this->account);

        return Subscriber::factory()->create($attributes + ['expires_at' => now()->addDays(5)]);
    }

    private function foreign(): Subscriber
    {
        return app(TenantContext::class)->runAs($this->account('Rival'), fn () => Subscriber::factory()->create());
    }

    private function start(array $ids): string
    {
        $this->post(route('subscribers.bulk.compensation.start'), ['subscriber_ids' => $ids])->assertRedirect();

        return session('subscribers.bulk_compensation.run');
    }

    private function preview(string $run, array $data = []): string
    {
        $this->post(route('subscribers.bulk.compensation.preview', $run), $data + ['amount' => 2, 'unit' => 'hours', 'compensation_note' => 'Outage'])
            ->assertRedirect(route('subscribers.bulk.compensation.review', $run));

        return session('subscribers.bulk_compensation.preview.revision');
    }

    private function expiry(Subscriber $subscriber): ?CarbonImmutable
    {
        return app(TenantContext::class)->runAs($subscriber->account_id, fn () => Subscriber::query()->findOrFail($subscriber->id)->expires_at);
    }

    public function test_the_list_offers_bulk_actions_by_permission_and_keeps_import_and_export(): void
    {
        $this->subscriber();
        Route::get('imports', fn () => 'ok')->name('imports.create');
        Route::get('exports/subscribers', fn () => 'ok')->name('exports.subscribers');
        Route::getRoutes()->refreshNameLookups();

        $this->actingAs($this->owner)->get(route('subscribers.index'))->assertOk()
            ->assertSee('name="subscriber_ids[]"', false)
            ->assertSee(route('subscribers.bulk.message'))
            ->assertSee(route('subscribers.bulk.compensation.start'))
            ->assertSee('>Import<', false)
            ->assertSee('>Export CSV<', false);

        $this->actingAs($this->member($this->account, 'support'))->get(route('subscribers.index'))->assertOk()
            ->assertSee(route('subscribers.bulk.message'))
            ->assertDontSee(route('subscribers.bulk.compensation.start'));

        $this->actingAs($this->member($this->account, 'viewer'))->get(route('subscribers.index'))->assertOk()
            ->assertDontSee('name="subscriber_ids[]"', false);
    }

    public function test_selected_subscribers_are_preselected_in_compose(): void
    {
        $a = $this->subscriber(['name' => 'Alpha']);
        $b = $this->subscriber(['name' => 'Bravo']);

        $response = $this->actingAs($this->member($this->account, 'support'))
            ->post(route('subscribers.bulk.message'), ['subscriber_ids' => [$b->id, $a->id]])
            ->assertRedirect(route('messages.compose'))
            ->assertSessionHasInput('subscriber_ids', [$a->id, $b->id]);

        $this->get($response->headers->get('Location'))->assertOk()
            ->assertViewHas('selected', fn ($selected) => array_column($selected, 'id') === [$a->id, $b->id]);
    }

    public function test_bulk_messages_validate_the_selection(): void
    {
        $mine = $this->subscriber();
        $foreign = $this->foreign();
        $this->actingAs($this->owner)->from(route('subscribers.index'));

        $this->post(route('subscribers.bulk.message'), [])->assertSessionHasErrors('subscriber_ids');
        $this->post(route('subscribers.bulk.message'), ['subscriber_ids' => [$mine->id, $foreign->id]])
            ->assertRedirect(route('subscribers.index'))->assertSessionHasErrors('subscriber_ids');
        $this->post(route('subscribers.bulk.message'), ['subscriber_ids' => ['abc']])->assertSessionHasErrors('subscriber_ids.0');

        config(['messaging.compose.max_recipients' => 1]);
        $this->post(route('subscribers.bulk.message'), ['subscriber_ids' => [$mine->id, $this->subscriber()->id]])
            ->assertSessionHasErrors('subscriber_ids');

        $this->actingAs($this->member($this->account, 'technician'))
            ->post(route('subscribers.bulk.message'), ['subscriber_ids' => [$mine->id]])->assertForbidden();
    }

    public function test_compensation_is_previewed_and_applied_once(): void
    {
        $a = $this->subscriber(['name' => 'Alpha']);
        $b = $this->subscriber(['name' => 'Bravo', 'expires_at' => now()->subDay()]);
        $c = $this->subscriber(['name' => 'Charlie', 'expires_at' => null]);

        $this->actingAs($this->owner);
        $run = $this->start([$a->id, $b->id, $c->id]);

        $this->get(route('subscribers.bulk.compensation.edit', $run))->assertOk()->assertSee('Alpha')->assertSee('Skipped: No expiry');

        $revision = $this->preview($run);
        $this->get(route('subscribers.bulk.compensation.review', $run))->assertOk()
            ->assertSee('Review compensation')->assertSee('2 hours')->assertSee('15 Jan 2027, 14:00')->assertSee('Skipped subscribers');

        $this->assertTrue($this->expiry($a)->equalTo(now()->addDays(5)));

        $draft = session('subscribers.bulk_compensation');

        $this->post(route('subscribers.bulk.compensation.apply', $run), ['revision' => $revision])
            ->assertRedirect(route('subscribers.index'))
            ->assertSessionHas('success', 'Compensated 2 subscribers with 2 hours. Skipped 1.');

        $this->assertTrue($this->expiry($a)->equalTo(now()->addDays(5)->addHours(2)));
        $this->assertTrue($this->expiry($b)->equalTo(now()->addHours(2)));
        $this->assertNull($this->expiry($c));

        $this->post(route('subscribers.bulk.compensation.apply', $run), ['revision' => $revision])
            ->assertSessionHas('error', 'This compensation run was already applied.');

        $this->withSession(['subscribers.bulk_compensation' => $draft])
            ->post(route('subscribers.bulk.compensation.apply', $run), ['revision' => $revision])
            ->assertSessionHas('error', 'This compensation run was already applied.');

        $this->useTenant($this->account);
        $this->assertTrue(app(BulkCompensation::class)->apply($run, [$a->id], 120, 'Outage')['duplicate']);
        $this->assertSame(2, ServiceExtension::query()->count());
        $this->assertSame(2, AuditLog::query()->where('action', 'subscriber.compensated')->count());
        $this->assertSame($run, AuditLog::query()->where('action', BulkCompensation::ACTION)->sole()->context['run']);
    }

    public function test_compensation_needs_a_current_preview_and_reconfirmation(): void
    {
        $a = $this->subscriber();
        $this->actingAs($this->owner);
        $run = $this->start([$a->id]);

        $this->post(route('subscribers.bulk.compensation.apply', $run), ['revision' => 'x'])
            ->assertRedirect(route('subscribers.bulk.compensation.edit', $run));

        $this->post(route('subscribers.bulk.compensation.preview', $run), ['amount' => 400, 'unit' => 'days', 'compensation_note' => 'x'])
            ->assertSessionHasErrors('amount');
        $this->post(route('subscribers.bulk.compensation.preview', $run), ['amount' => 1, 'unit' => 'hours'])
            ->assertSessionHasErrors('compensation_note');

        $old = $this->preview($run);
        $new = $this->preview($run, ['amount' => 3]);

        $this->post(route('subscribers.bulk.compensation.apply', $run), ['revision' => $old])
            ->assertRedirect(route('subscribers.bulk.compensation.review', $run))->assertSessionHas('error');

        $this->withoutPasswordConfirmation()
            ->post(route('subscribers.bulk.compensation.apply', $run), ['revision' => $new])
            ->assertRedirect(route('password.confirm'));

        $this->assertTrue($this->expiry($a)->equalTo(now()->addDays(5)));

        $this->travel(31)->minutes();
        $this->get(route('subscribers.bulk.compensation.review', $run))
            ->assertRedirect(route('subscribers.index'))->assertSessionHas('error');
    }

    public function test_compensation_checks_permission_and_ownership(): void
    {
        $mine = $this->subscriber();
        $foreign = $this->foreign();

        $this->actingAs($this->member($this->account, 'support'))
            ->post(route('subscribers.bulk.compensation.start'), ['subscriber_ids' => [$mine->id]])->assertForbidden();

        $this->actingAs($this->owner);
        $this->post(route('subscribers.bulk.compensation.start'), ['subscriber_ids' => [$mine->id, $foreign->id]])
            ->assertSessionHasErrors('subscriber_ids');

        $run = $this->start([$mine->id]);
        $revision = $this->preview($run);

        $this->actingAs($this->member($this->account, 'admin'))
            ->post(route('subscribers.bulk.compensation.apply', $run), ['revision' => $revision])
            ->assertRedirect(route('subscribers.index'))->assertSessionHas('error');

        $this->useTenant($this->account);
        $result = app(BulkCompensation::class)->apply('other-run', [$foreign->id], 60, 'x');
        $this->assertSame(0, $result['compensated']);
        $this->assertSame(0, ServiceExtension::query()->count());
    }

    public function test_subscribers_without_expiry_cannot_be_previewed(): void
    {
        $none = $this->subscriber(['expires_at' => null]);
        $this->actingAs($this->owner);
        $run = $this->start([$none->id]);

        $this->get(route('subscribers.bulk.compensation.edit', $run))->assertOk()->assertDontSee('Preview compensation');
        $this->post(route('subscribers.bulk.compensation.preview', $run), ['amount' => 1, 'unit' => 'hours', 'compensation_note' => 'x'])
            ->assertSessionHasErrors('subscriber_ids');
    }
}
