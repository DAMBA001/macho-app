<?php

namespace Tests\Feature\Operations;

use App\Enums\EquipmentStatus;
use App\Enums\SubscriberStatus;
use App\Models\Equipment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EquipmentInventoryTest extends TestCase
{
    use CreatesOperations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOperations();
    }

    private function input(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Rooftop CPE',
            'type' => 'cpe',
            'status' => 'in_stock',
            'model' => 'LHG 5',
            'serial_number' => 'SN-001',
            'mac_address' => 'aa-bb-cc-dd-ee-01',
            'supplier' => 'Net Supplies',
            'purchased_on' => '2026-10-01',
            'warranty_ends_on' => '2027-10-01',
            'price' => '200,000',
            'paid' => '150000',
            'notes' => 'Spare unit',
        ];
    }

    public function test_staff_can_manage_the_inventory(): void
    {
        $site = $this->site();
        $this->actingAs($this->owner);

        $this->get(route('equipment.index'))->assertOk()->assertSee('No equipment yet');
        $this->get(route('equipment.create'))->assertOk();
        $this->post(route('equipment.store'), $this->input(['site_id' => $site->id]))->assertRedirect();

        $item = Equipment::query()->sole();
        $this->assertSame('AA:BB:CC:DD:EE:01', $item->mac_address);
        $this->assertSame(200000, $item->price_minor);
        $this->assertSame(150000, $item->paid_minor);
        $this->assertSame(50000, $item->balance()->minor);
        $this->assertSame('2027-10-01', $item->warranty_ends_on->toDateString());
        $this->assertSame(1, $this->audited('equipment.created'));

        $this->get(route('equipment.index'))->assertOk()->assertSee('Rooftop CPE')->assertSee('UGX 50,000 unpaid');
        $this->get(route('equipment.show', $item))->assertOk()->assertSee('Net Supplies')->assertSee('Spare unit');
        $this->get(route('equipment.edit', $item))->assertOk();

        $this->assertSame(1, $this->get(route('equipment.index', ['q' => 'aabbccddee01']))->viewData('items')->total());
        $this->assertSame(1, $this->get(route('equipment.index', ['q' => 'sn-001']))->viewData('items')->total());
        $this->assertSame(0, $this->get(route('equipment.index', ['type' => 'router']))->viewData('items')->total());
        $this->assertSame(1, $this->get(route('equipment.index', ['site_id' => $site->id, 'status' => 'in_stock']))->viewData('items')->total());

        $this->put(route('equipment.update', $item), $this->input(['paid' => '200000', 'status' => 'damaged']))
            ->assertRedirect(route('equipment.show', $item));
        $item->refresh();
        $this->assertSame(EquipmentStatus::Damaged, $item->status);
        $this->assertTrue($item->balance()->isZero());
        $this->assertSame(1, $this->audited('equipment.updated'));

        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->delete(route('equipment.destroy', $item))->assertRedirect(route('password.confirm'));
        $this->actingAs($this->owner)->delete(route('equipment.destroy', $item))->assertRedirect(route('equipment.index'));
        $this->assertSame(0, Equipment::query()->count());
        $this->assertSame(1, $this->audited('equipment.deleted'));
    }

    public function test_invalid_equipment_is_refused(): void
    {
        Equipment::factory()->create(['serial_number' => 'TAKEN-1', 'mac_address' => '11:22:33:44:55:66']);
        $this->actingAs($this->owner);

        $this->post(route('equipment.store'), $this->input(['mac_address' => 'nope']))->assertSessionHasErrors('mac_address');
        $this->post(route('equipment.store'), $this->input(['mac_address' => '11-22-33-44-55-66']))->assertSessionHasErrors('mac_address');
        $this->post(route('equipment.store'), $this->input(['serial_number' => 'taken-1']))->assertSessionHasErrors('serial_number');
        $this->post(route('equipment.store'), $this->input(['paid' => '300000']))->assertSessionHasErrors('paid');
        $this->post(route('equipment.store'), $this->input(['price' => '-1']))->assertSessionHasErrors('price');
        $this->post(route('equipment.store'), $this->input(['warranty_ends_on' => '2026-01-01']))->assertSessionHasErrors('warranty_ends_on');
        $this->post(route('equipment.store'), $this->input(['status' => 'assigned']))->assertSessionHasErrors('status');

        $rival = $this->makeAccount('Rival');
        $this->post(route('equipment.store'), $this->input(['site_id' => $this->site('Theirs', $rival)->id]))->assertSessionHasErrors('site_id');
        $this->post(route('equipment.store'), $this->input(['subscriber_id' => $this->subscriber([], $rival)->id]))->assertSessionHasErrors('subscriber_id');

        // Another account may hold the same serial number.
        $this->as($rival, fn () => Equipment::factory()->create(['serial_number' => 'SN-001']));
        $this->post(route('equipment.store'), $this->input())->assertSessionHasNoErrors();
        $this->assertSame(2, Equipment::query()->count());
    }

    public function test_warranty_filters(): void
    {
        Equipment::factory()->create(['warranty_ends_on' => now()->addDays(10)->toDateString()]);
        Equipment::factory()->create(['warranty_ends_on' => now()->addYear()->toDateString()]);
        Equipment::factory()->create(['warranty_ends_on' => now()->subDays(5)->toDateString()]);

        $this->actingAs($this->owner);
        $this->assertSame(2, $this->get(route('equipment.index', ['warranty' => 'active']))->viewData('items')->total());
        $this->assertSame(1, $this->get(route('equipment.index', ['warranty' => 'expiring']))->viewData('items')->total());
        $this->assertSame(1, $this->get(route('equipment.index', ['warranty' => 'expired']))->viewData('items')->total());
    }

    public function test_equipment_can_be_assigned_and_returned(): void
    {
        $item = Equipment::factory()->create();
        $subscriber = $this->subscriber(['name' => 'Grace Auma', 'account_number' => 'AC100']);
        $this->actingAs($this->member('technician'));

        $this->get(route('equipment.show', ['equipment' => $item, 'subscriber_id' => $subscriber->id]))->assertOk()->assertSee('value="AC100"', false);

        $this->post(route('equipment.assign', $item), ['account_number' => 'ac100', 'note' => 'Installed in lounge'])
            ->assertRedirect(route('equipment.show', $item));
        $item->refresh();
        $this->assertSame(EquipmentStatus::Assigned, $item->status);
        $this->assertSame($subscriber->id, (int) $item->subscriber_id);
        $this->assertSame(1, $this->audited('equipment.assigned'));

        $this->get(route('equipment.show', $item))->assertOk()->assertSee('Grace Auma')->assertSee('Installed in lounge');
        $this->get(route('equipment.edit', $item))->assertOk()->assertSee('Record a return to change the status.');

        $this->post(route('equipment.assign', $item), ['account_number' => 'AC100'])->assertSessionHasErrors('account_number');
        $this->delete(route('equipment.destroy', $item))->assertSessionHas('error');

        // Editing keeps the assignment.
        $this->put(route('equipment.update', $item), $this->input(['status' => 'sold']))->assertSessionHasNoErrors();
        $this->assertSame(EquipmentStatus::Assigned, $item->refresh()->status);

        $this->post(route('equipment.return', $item), ['condition' => 'sold'])->assertSessionHasErrors('condition');
        $this->post(route('equipment.return', $item), ['condition' => 'damaged', 'note' => 'Cracked case'])
            ->assertRedirect(route('equipment.show', $item));
        $item->refresh();
        $this->assertSame(EquipmentStatus::Damaged, $item->status);
        $this->assertNull($item->subscriber_id);
        $this->assertSame(1, $this->audited('equipment.returned'));
        $this->get(route('equipment.show', $item))->assertSee('Returned by')->assertSee('Cracked case');

        $this->post(route('equipment.return', $item), ['condition' => 'returned'])->assertSessionHas('error');
        $this->post(route('equipment.assign', $item), ['account_number' => 'AC100'])->assertSessionHasErrors('account_number');
    }

    public function test_assignment_refuses_unknown_blocked_deleted_and_foreign_subscribers(): void
    {
        $item = Equipment::factory()->create();
        $this->subscriber(['account_number' => 'BLOCKED1', 'status' => SubscriberStatus::Blocked]);
        $this->subscriber(['account_number' => 'GONE1'])->delete();
        $this->subscriber(['account_number' => 'RIVAL1'], $this->makeAccount('Rival'));

        $this->actingAs($this->owner);
        foreach (['NONE', 'BLOCKED1', 'GONE1', 'RIVAL1'] as $number) {
            $this->post(route('equipment.assign', $item), ['account_number' => $number])->assertSessionHasErrors('account_number');
        }

        $this->assertSame(EquipmentStatus::InStock, $item->refresh()->status);
    }

    public function test_recovery_lists_equipment_of_expired_blocked_and_deleted_subscribers(): void
    {
        $this->actingAs($this->owner)->get(route('equipment.recovery'))->assertOk()->assertSee('Nothing to recover');

        $active = $this->subscriber(['name' => 'Active Customer']);
        $grace = $this->subscriber(['name' => 'Grace Customer', 'expires_at' => now()->subHour(), 'grace_until' => now()->addDay()]);
        $expired = $this->subscriber(['name' => 'Expired Customer', 'expires_at' => now()->subDay()]);
        $blocked = $this->subscriber(['name' => 'Blocked Customer', 'status' => SubscriberStatus::Blocked, 'blocked_at' => now()]);
        $deleted = $this->subscriber(['name' => 'Deleted Customer']);

        $held = [];
        foreach ([$active, $grace, $expired, $blocked, $deleted] as $subscriber) {
            $held[$subscriber->name] = Equipment::factory()->assignedTo($subscriber)->create();
        }
        $deleted->delete();
        Equipment::factory()->create();

        $response = $this->get(route('equipment.recovery'))->assertOk()
            ->assertSee('Expired Customer')->assertSee('Blocked Customer')->assertSee('Deleted Customer')
            ->assertDontSee('Active Customer')->assertDontSee('Grace Customer');
        $this->assertSame(3, $response->viewData('items')->total());
        $this->assertSame(3, $this->get(route('equipment.index'))->viewData('recoveryCount'));

        $item = $held['Deleted Customer']->refresh();
        $this->assertSame('Deleted Customer', $item->subscriber->name);
        $this->assertSame('Deleted', $item->recoveryReason());
        $this->get(route('equipment.show', $item))->assertOk()->assertSee('the subscriber is deleted');

        $this->post(route('equipment.return', $item), ['condition' => 'returned', 'from' => 'recovery'])
            ->assertRedirect(route('equipment.recovery'));
        $this->assertSame(EquipmentStatus::Returned, $item->refresh()->status);
        $this->assertSame(2, Equipment::query()->toRecover()->count());
    }

    public function test_index_filters_by_subscriber(): void
    {
        $one = $this->subscriber(['name' => 'One']);
        $two = $this->subscriber(['name' => 'Two']);
        $mine = Equipment::factory()->assignedTo($one)->create();
        Equipment::factory()->assignedTo($two)->create();
        Equipment::factory()->create();

        $this->actingAs($this->owner);
        $items = $this->get(route('equipment.index', ['subscriber_id' => $one->id]))->assertOk()->viewData('items');
        $this->assertSame([$mine->id], $items->pluck('id')->all());

        $this->get(route('equipment.create', ['subscriber_id' => $one->id]))->assertOk()->assertSee('assign this equipment to One');
        $this->post(route('equipment.store'), $this->input(['subscriber_id' => $one->id]))
            ->assertRedirect(route('equipment.show', ['equipment' => Equipment::query()->latest('id')->first(), 'subscriber_id' => $one->id]));

        $one->delete();
        $this->assertSame(1, $this->get(route('equipment.index', ['subscriber_id' => $one->id]))->assertOk()->viewData('items')->total());

        $foreign = $this->subscriber([], $this->makeAccount('Rival'));
        $this->get(route('equipment.index', ['subscriber_id' => $foreign->id]))->assertSessionHasErrors('subscriber_id');
    }

    public function test_access_point_link_is_shown_only_to_users_who_can_open_it(): void
    {
        $ap = Equipment::factory()->create(['type' => 'access_point']);

        $this->actingAs($this->member('technician'))->get(route('equipment.index'))->assertSee('data-access-points-link', false);
        $this->get(route('equipment.show', $ap))->assertSee('data-access-points-link', false);
        $this->assertSame(route('access-points.index'), $this->get(route('equipment.index'))->viewData('accessPointsUrl'));
        $this->get(route('access-points.index'))->assertOk();

        $this->actingAs($this->member('finance'))->get(route('equipment.index'))->assertOk()->assertDontSee('data-access-points-link', false);
        $this->get(route('equipment.show', $ap))->assertOk()->assertDontSee('data-access-points-link', false);
        $this->get(route('access-points.index'))->assertForbidden();
    }

    public function test_equipment_permissions(): void
    {
        $item = Equipment::factory()->create();

        $this->actingAs($this->member('sales'));
        $this->get(route('equipment.index'))->assertForbidden();
        $this->get(route('equipment.recovery'))->assertForbidden();
        $this->get(route('equipment.show', $item))->assertForbidden();

        foreach (['viewer', 'support', 'finance'] as $role) {
            $this->actingAs($this->member($role));
            $this->get(route('equipment.index'))->assertOk()->assertDontSee('Add equipment');
            $this->get(route('equipment.recovery'))->assertOk();
            $this->get(route('equipment.show', $item))->assertOk()->assertDontSee('Assign equipment');
            $this->get(route('equipment.create'))->assertForbidden();
            $this->get(route('equipment.edit', $item))->assertForbidden();
            $this->post(route('equipment.store'), $this->input())->assertForbidden();
            $this->put(route('equipment.update', $item), $this->input())->assertForbidden();
            $this->post(route('equipment.assign', $item), ['account_number' => 'X'])->assertForbidden();
            $this->post(route('equipment.return', $item), ['condition' => 'returned'])->assertForbidden();
            $this->delete(route('equipment.destroy', $item))->assertForbidden();
        }
    }

    public function test_equipment_of_other_accounts_is_hidden(): void
    {
        $rival = $this->makeAccount('Rival');
        $theirSubscriber = $this->subscriber(['expires_at' => now()->subDay()], $rival);
        $theirs = $this->as($rival, fn () => Equipment::factory()->assignedTo($theirSubscriber)->create(['name' => 'Rival router']));

        $this->actingAs($this->owner);
        $this->get(route('equipment.index'))->assertOk()->assertDontSee('Rival router');
        $this->get(route('equipment.recovery'))->assertOk()->assertDontSee('Rival router');
        $this->get(route('equipment.show', $theirs))->assertNotFound();
        $this->get(route('equipment.edit', $theirs))->assertNotFound();
        $this->put(route('equipment.update', $theirs), $this->input())->assertNotFound();
        $this->post(route('equipment.assign', $theirs), ['account_number' => 'X'])->assertNotFound();
        $this->post(route('equipment.return', $theirs), ['condition' => 'returned'])->assertNotFound();
        $this->delete(route('equipment.destroy', $theirs))->assertNotFound();
    }
}
