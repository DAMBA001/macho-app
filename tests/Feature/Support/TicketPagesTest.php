<?php

namespace Tests\Feature\Support;

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\Ticket;
use App\Models\TicketComment;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class TicketPagesTest extends TestCase
{
    use CreatesSupport, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupport();
    }

    public function test_every_route_has_a_permission(): void
    {
        $routes = collect(Route::getRoutes())->filter(fn ($route) => Str::startsWith((string) $route->getName(), ['tickets.', 'leads.']));
        $this->assertCount(14, $routes);

        foreach ($routes as $route) {
            $this->assertTrue(collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'can:')), $route->getName());
        }

        $this->assertSame('tickets', Route::getRoutes()->getByName('tickets.index')->uri());
        $this->assertSame('leads', Route::getRoutes()->getByName('leads.index')->uri());
    }

    public function test_permissions_are_enforced(): void
    {
        $ticket = $this->ticket();

        $this->actingAs($this->member('sales'))->get(route('tickets.index'))->assertForbidden();
        $this->get(route('tickets.show', $ticket))->assertForbidden();

        $this->actingAs($this->member('viewer'))->get(route('tickets.index'))->assertOk()->assertDontSee('New ticket');
        $this->get(route('tickets.show', $ticket))->assertOk()->assertDontSee('Update ticket')->assertDontSee('Add a comment');
        $this->get(route('tickets.create'))->assertForbidden();
        $this->post(route('tickets.store'), ['subject' => 'Nope'])->assertForbidden();
        $this->put(route('tickets.update', $ticket), ['status' => 'closed'])->assertForbidden();
        $this->post(route('tickets.comments.store', $ticket), ['body' => 'Nope', 'visibility' => 'public'])->assertForbidden();

        $this->assertSame(TicketStatus::Open, $ticket->fresh()->status);
    }

    public function test_tickets_of_other_accounts_are_hidden(): void
    {
        $other = $this->makeAccount('Other');
        $theirs = $this->subscriber([], $other);
        $ticket = $this->ticket(['subject' => 'Rival outage', 'subscriber_id' => $theirs->id], $other);

        $this->actingAs($this->owner)->get(route('tickets.index'))->assertOk()->assertDontSee('Rival outage');
        $this->get(route('tickets.index', ['subscriber_id' => $theirs->id]))->assertSessionHasErrors('subscriber_id');
        $this->get(route('tickets.show', $ticket))->assertNotFound();
        $this->put(route('tickets.update', $ticket), ['status' => 'closed'])->assertNotFound();
        $this->post(route('tickets.comments.store', $ticket), ['body' => 'Hi', 'visibility' => 'public'])->assertNotFound();
        $this->post(route('tickets.store'), ['subject' => 'Mine', 'subscriber_id' => $theirs->id])->assertSessionHasErrors('subscriber_id');
        $this->post(route('tickets.store'), ['subject' => 'Mine', 'assigned_to' => $this->member('owner', $other)->id])->assertSessionHasErrors('assigned_to');

        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_staff_open_a_ticket_in_the_workspace_timezone(): void
    {
        $subscriber = $this->subscriber(['name' => 'Grace Nakato']);
        $tech = $this->member('technician');

        $this->actingAs($this->owner)->get(route('tickets.create', ['subscriber_id' => $subscriber->id]))
            ->assertOk()->assertSee('Grace Nakato');

        $this->post(route('tickets.store'), [
            'subscriber_id' => $subscriber->id,
            'subject' => 'Router keeps rebooting',
            'description' => "Twice a day\nSince Monday",
            'category' => 'equipment',
            'priority' => 'high',
            'assigned_to' => $tech->id,
            'due_at' => '2030-01-02T10:00',
        ])->assertRedirect()->assertSessionHas('success');

        $ticket = Ticket::query()->sole();
        $this->assertSame('TKT-000001', $ticket->number);
        $this->assertSame($subscriber->id, (int) $ticket->subscriber_id);
        $this->assertSame($tech->id, (int) $ticket->assigned_to);
        $this->assertTrue($ticket->due_at->equalTo(CarbonImmutable::parse('2030-01-02 07:00', 'UTC')));

        $this->get(route('tickets.show', $ticket))->assertOk()->assertSee('Router keeps rebooting')->assertSee('2 Jan 2030, 10:00');

        $this->from(route('tickets.create'))->post(route('tickets.store'), ['subject' => ''])->assertSessionHasErrors('subject');
        $this->from(route('tickets.create'))->post(route('tickets.store'), ['subject' => ['x']])->assertSessionHasErrors('subject');
        $this->from(route('tickets.create'))->followingRedirects()->post(route('tickets.store'), ['subject' => ['x'], 'description' => ['y']])->assertOk()->assertSee('New ticket');
    }

    public function test_the_list_filters_and_highlights_overdue_tickets(): void
    {
        $grace = $this->subscriber(['name' => 'Grace Nakato']);
        $paul = $this->subscriber(['name' => 'Paul Okello']);
        $late = $this->ticket(['subject' => 'Late issue', 'subscriber_id' => $grace->id, 'due_at' => now()->subHour(), 'priority' => 'urgent', 'category' => 'billing', 'assigned_to' => $this->owner->id]);
        $done = $this->ticket(['subject' => 'Done issue', 'subscriber_id' => $paul->id, 'status' => 'resolved', 'due_at' => now()->subDay(), 'resolution' => 'Fixed']);

        $this->actingAs($this->owner);
        $ids = fn (array $query) => $this->get(route('tickets.index', $query))->assertOk()->viewData('tickets')->pluck('id')->all();

        $this->assertSame([$done->id, $late->id], $ids([]));
        $this->assertSame([$late->id], $ids(['subscriber_id' => $grace->id]));
        $this->assertSame([$late->id], $ids(['status' => 'overdue']));
        $this->assertSame([$late->id], $ids(['status' => 'active']));
        $this->assertSame([$done->id], $ids(['status' => 'resolved']));
        $this->assertSame([$late->id], $ids(['priority' => 'urgent']));
        $this->assertSame([$late->id], $ids(['category' => 'billing']));
        $this->assertSame([$late->id], $ids(['assignee' => 'me']));
        $this->assertSame([$late->id], $ids(['assignee' => $this->owner->id]));
        $this->assertSame([$done->id], $ids(['assignee' => 'none']));
        $this->assertSame([$done->id], $ids(['q' => 'okello']));
        $this->assertSame([$late->id], $ids(['q' => $late->number]));

        $this->assertSame(0, $this->get(route('tickets.index', ['subscriber_id' => $paul->id]))->viewData('summary')['active']);
        $this->assertSame(1, $this->get(route('tickets.index', ['subscriber_id' => $grace->id]))->viewData('summary')['overdue']);

        $html = $this->get(route('tickets.index'))->getContent();
        $this->assertSame(1, substr_count($html, 'data-overdue'));
        $this->get(route('tickets.show', $late))->assertSee('This ticket is overdue.');

        $grace->delete();
        $this->get(route('tickets.index', ['subscriber_id' => $grace->id]))->assertOk()->assertSee('Grace Nakato (deleted)');
        $this->get(route('tickets.show', $late))->assertOk()->assertSee('Grace Nakato (deleted)');
    }

    public function test_staff_update_and_resolve_a_ticket(): void
    {
        $ticket = $this->ticket();
        $tech = $this->member('technician');
        $form = [
            'status' => 'in_progress',
            'priority' => 'urgent',
            'category' => 'speed',
            'assigned_to' => $tech->id,
            'due_at' => '2030-05-01T09:30',
            'resolution' => '',
        ];

        $this->actingAs($this->owner)->put(route('tickets.update', $ticket), $form)->assertSessionHas('success');

        $ticket->refresh();
        $this->assertSame(TicketStatus::InProgress, $ticket->status);
        $this->assertSame(TicketPriority::Urgent, $ticket->priority);
        $this->assertSame('speed', $ticket->category);
        $this->assertSame($tech->id, (int) $ticket->assigned_to);
        $this->assertTrue($ticket->due_at->equalTo(CarbonImmutable::parse('2030-05-01 06:30', 'UTC')));
        $this->assertSame(1, $this->audited('ticket.updated'));

        $this->put(route('tickets.update', $ticket), ['status' => 'resolved'] + $form)->assertSessionHasErrors('resolution', null, 'ticket');
        $this->followingRedirects()->put(route('tickets.update', $ticket), ['status' => 'resolved'] + $form)->assertOk()->assertSee('Record a resolution before resolving this ticket.');

        $this->put(route('tickets.update', $ticket), ['status' => 'resolved', 'resolution' => 'Replaced the cable'] + $form)->assertSessionHas('success');
        $ticket->refresh();
        $this->assertSame(TicketStatus::Resolved, $ticket->status);
        $this->assertSame('Replaced the cable', $ticket->resolution);
        $this->assertNotNull($ticket->resolved_at);

        $tech->forceFill(['is_active' => false])->save();
        $this->put(route('tickets.update', $ticket), ['status' => 'open', 'due_at' => '', 'resolution' => 'Replaced the cable'] + $form)->assertSessionHas('success');
        $ticket->refresh();
        $this->assertNull($ticket->resolved_at);
        $this->assertNull($ticket->due_at);
    }

    public function test_staff_add_public_and_internal_comments(): void
    {
        $ticket = $this->ticket(['subscriber_id' => $this->subscriber()->id]);
        $this->actingAs($this->owner);

        $this->post(route('tickets.comments.store', $ticket), ['body' => 'We are on it', 'visibility' => 'public'])->assertSessionHas('success');
        $this->post(route('tickets.comments.store', $ticket), ['body' => '<b>Check the pole</b>', 'visibility' => 'internal'])->assertSessionHas('success');
        $this->post(route('tickets.comments.store', $ticket), ['body' => '', 'visibility' => 'public'])->assertSessionHasErrors('body', null, 'comment');
        $this->post(route('tickets.comments.store', $ticket), ['body' => 'x'])->assertSessionHasErrors('visibility', null, 'comment');

        $comments = TicketComment::query()->orderBy('id')->get();
        $this->assertSame([false, true], $comments->pluck('is_internal')->all());
        $this->assertSame($this->owner->id, (int) $comments[0]->user_id);

        $this->get(route('tickets.show', $ticket))
            ->assertSee('data-comment="public"', false)
            ->assertSee('data-comment="internal"', false)
            ->assertSee('&lt;b&gt;Check the pole&lt;/b&gt;', false);
    }
}
