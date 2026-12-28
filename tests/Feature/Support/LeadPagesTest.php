<?php

namespace Tests\Feature\Support;

use App\Contracts\SubscriberService;
use App\Enums\LeadStage;
use App\Enums\PackageStatus;
use App\Enums\SubscriberType;
use App\Models\Lead;
use App\Models\Subscriber;
use App\Services\Subscribers\SubscriberActionException;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class LeadPagesTest extends TestCase
{
    use CreatesSupport, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupport();
    }

    public function test_permissions_are_enforced(): void
    {
        $lead = $this->lead();

        $this->actingAs($this->member('technician'))->get(route('leads.index'))->assertForbidden();
        $this->get(route('leads.show', $lead))->assertForbidden();
        $this->post(route('leads.store'), ['name' => 'A', 'phone' => '0700123456'])->assertForbidden();

        $this->deny('leads.manage');
        $this->actingAs($this->owner)->get(route('leads.index'))->assertOk()->assertDontSee('New lead');
        $this->get(route('leads.show', $lead))->assertOk()->assertDontSee('Convert to subscriber')->assertDontSee('Link an existing subscriber');
        $this->get(route('leads.edit', $lead))->assertForbidden();
        $this->put(route('leads.update', $lead), ['name' => 'B'])->assertForbidden();
        $this->post(route('leads.convert', $lead))->assertForbidden();
        $this->post(route('leads.link', $lead))->assertForbidden();
    }

    public function test_converting_needs_subscribers_create(): void
    {
        $lead = $this->lead();
        $package = $this->package();
        $this->deny('subscribers.create');

        $this->actingAs($this->member('sales'))->get(route('leads.show', $lead))
            ->assertOk()->assertDontSee('Convert to subscriber')->assertSee('Link an existing subscriber');
        $this->post(route('leads.convert', $lead), ['type' => 'pppoe', 'package_id' => $package->id])->assertForbidden();

        $this->assertFalse($lead->fresh()->isConverted());
    }

    public function test_leads_of_other_accounts_are_hidden(): void
    {
        $other = $this->makeAccount('Other');
        $theirs = $this->lead(['name' => 'Rival Prospect'], $other);
        $mine = $this->lead();

        $this->actingAs($this->owner)->get(route('leads.index'))->assertOk()->assertDontSee('Rival Prospect');
        $this->get(route('leads.show', $theirs))->assertNotFound();
        $this->get(route('leads.edit', $theirs))->assertNotFound();
        $this->put(route('leads.update', $theirs), ['name' => 'X'])->assertNotFound();
        $this->post(route('leads.convert', $theirs), ['type' => 'pppoe', 'package_id' => $this->package()->id])->assertNotFound();
        $this->post(route('leads.link', $theirs), ['subscriber_id' => $this->subscriber()->id])->assertNotFound();

        $this->post(route('leads.store'), ['name' => 'A', 'phone' => '0700123456', 'assigned_to' => $this->member('sales', $other)->id])->assertSessionHasErrors('assigned_to');
        $this->post(route('leads.store'), ['name' => 'A', 'phone' => '0700123456', 'package_id' => $this->package([], $other)->id])->assertSessionHasErrors('package_id');
        $this->post(route('leads.convert', $mine), ['type' => 'pppoe', 'package_id' => $this->package([], $other)->id])->assertSessionHasErrors('package_id', null, 'convert');
        $this->post(route('leads.link', $mine), ['subscriber_id' => $this->subscriber([], $other)->id])->assertSessionHasErrors('subscriber_id', null, 'link');

        $this->assertFalse($mine->fresh()->isConverted());
    }

    public function test_staff_add_and_update_a_lead(): void
    {
        $sales = $this->member('sales');
        $package = $this->package();

        $this->actingAs($sales)->get(route('leads.create'))->assertOk();
        $this->post(route('leads.store'), [
            'name' => 'Joan Atim',
            'phone' => '0700 123456',
            'email' => 'joan@example.com',
            'address' => 'Ntinda',
            'source' => 'Referral',
            'stage' => 'contacted',
            'assigned_to' => $sales->id,
            'package_id' => $package->id,
            'next_action' => 'Site visit',
            'next_action_at' => '2030-03-04T14:00',
            'notes' => 'Wants fibre',
        ])->assertRedirect()->assertSessionHas('success');

        $lead = Lead::query()->sole();
        $this->assertSame('+256700123456', $lead->phone);
        $this->assertSame(LeadStage::Contacted, $lead->stage);
        $this->assertTrue($lead->next_action_at->equalTo(CarbonImmutable::parse('2030-03-04 11:00', 'UTC')));
        $this->assertSame(1, $this->audited('lead.created'));

        $this->get(route('leads.index'))->assertOk()
            ->assertSee('Joan Atim')->assertSee('Contacted')->assertSee($sales->name)->assertSee('Referral')->assertSee('Site visit');

        $this->get(route('leads.edit', $lead))->assertOk()->assertSee('2030-03-04T14:00');
        $this->put(route('leads.update', $lead), ['stage' => 'survey', 'next_action' => 'Send quote'])->assertSessionHas('success');
        $this->assertSame(LeadStage::Survey, $lead->fresh()->stage);
        $this->assertSame(1, $this->audited('lead.updated'));

        $this->put(route('leads.update', $lead), ['stage' => 'converted'])->assertSessionHasErrors('stage');
        $this->put(route('leads.update', $lead), ['phone' => '12'])->assertSessionHasErrors('phone');
        $this->put(route('leads.update', $lead), ['package_id' => $this->package(['status' => PackageStatus::Off])->id])->assertSessionHasErrors('package_id');

        $package->delete();
        $this->get(route('leads.edit', $lead))->assertOk()->assertSee($package->name.' (archived)');
        $this->put(route('leads.update', $lead), ['package_id' => $package->id, 'notes' => 'Kept'])->assertSessionHas('success');
    }

    public function test_a_lead_converts_once(): void
    {
        $package = $this->package();
        $lead = $this->lead(['name' => 'Brian Mugisha', 'phone' => '+256700111222', 'package_id' => $package->id]);

        $this->actingAs($this->member('sales'))->get(route('leads.show', $lead))->assertOk()->assertSee('Convert to subscriber');

        $this->post(route('leads.convert', $lead), ['type' => 'pppoe', 'package_id' => $package->id])->assertSessionHas('success');

        $lead->refresh();
        $subscriber = Subscriber::query()->sole();
        $this->assertSame(LeadStage::Converted, $lead->stage);
        $this->assertSame($subscriber->id, (int) $lead->subscriber_id);
        $this->assertNotNull($lead->converted_at);
        $this->assertSame('Brian Mugisha', $subscriber->name);
        $this->assertSame('+256700111222', $subscriber->phone);
        $this->assertSame($lead->email, $subscriber->email);
        $this->assertSame(SubscriberType::Pppoe, $subscriber->type);
        $this->assertSame($package->id, (int) $subscriber->package_id);
        $this->assertSame(1, $this->audited('lead.converted'));

        $this->post(route('leads.convert', $lead), ['type' => 'pppoe', 'package_id' => $package->id])->assertSessionHasErrors('lead', null, 'convert');
        $this->post(route('leads.link', $lead), ['subscriber_id' => $subscriber->id])->assertSessionHasErrors('lead', null, 'link');
        $this->put(route('leads.update', $lead), ['stage' => 'new'])->assertSessionHasErrors('stage');
        $this->assertSame(1, Subscriber::query()->count());

        $subscriber->delete();
        $this->get(route('leads.show', $lead))->assertOk()->assertSee('Brian Mugisha (deleted)')->assertDontSee('Convert to subscriber');
        $this->get(route('leads.index'))->assertOk()->assertSee($subscriber->account_number.' (deleted)');
    }

    public function test_conversion_rejects_unavailable_packages(): void
    {
        $lead = $this->lead();
        $archived = $this->package();
        $archived->delete();
        $off = $this->package(['status' => PackageStatus::Off]);
        $hidden = $this->package(['status' => PackageStatus::Hidden]);

        $this->actingAs($this->owner);
        $options = collect($this->get(route('leads.show', $lead))->viewData('packageOptions'))->pluck('id')->all();
        $this->assertSame([(string) $hidden->id], $options);

        foreach ([$archived, $off] as $package) {
            $this->post(route('leads.convert', $lead), ['type' => 'pppoe', 'package_id' => $package->id])->assertSessionHasErrors('package_id', null, 'convert');
        }

        $this->post(route('leads.convert', $lead), ['type' => 'hotspot', 'package_id' => $hidden->id])->assertSessionHasErrors('package_id', null, 'convert');
        $this->post(route('leads.convert', $lead), ['type' => 'pppoe', 'package_id' => $hidden->id, 'username' => 'bad name'])->assertSessionHasErrors('username', null, 'convert');
        $this->followingRedirects()->post(route('leads.convert', $lead), ['type' => 'pppoe', 'package_id' => $hidden->id, 'username' => 'bad name'])->assertOk()->assertSee('bad name');

        $this->assertFalse($lead->fresh()->isConverted());
        $this->assertSame(0, Subscriber::query()->count());
    }

    public function test_subscriber_action_failures_are_shown(): void
    {
        $lead = $this->lead();
        $package = $this->package();
        $service = Mockery::mock(SubscriberService::class);
        $service->shouldReceive('create')->once()->andThrow(new SubscriberActionException('Subscriber limit reached.'));
        $this->app->instance(SubscriberService::class, $service);

        $this->actingAs($this->owner)->post(route('leads.convert', $lead), ['type' => 'pppoe', 'package_id' => $package->id])
            ->assertSessionHasErrors(['lead' => 'Subscriber limit reached.'], null, 'convert');

        $this->assertFalse($lead->fresh()->isConverted());
    }

    public function test_a_lead_links_to_an_existing_subscriber(): void
    {
        $subscriber = $this->subscriber(['phone' => '+256700333444']);
        $lead = $this->lead(['phone' => '+256700333444']);

        $this->actingAs($this->owner)->get(route('leads.show', $lead))->assertSee('has the same phone number');
        $this->post(route('leads.link', $lead), ['subscriber_id' => $subscriber->id])->assertSessionHas('success');

        $lead->refresh();
        $this->assertSame(LeadStage::Converted, $lead->stage);
        $this->assertSame($subscriber->id, (int) $lead->subscriber_id);
        $this->assertSame(1, Subscriber::query()->count());
        $this->assertSame(1, $this->audited('lead.linked'));
    }
}
