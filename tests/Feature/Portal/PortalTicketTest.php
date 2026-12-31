<?php

namespace Tests\Feature\Portal;

use App\Contracts\TicketService;
use App\Enums\AuditSource;
use App\Enums\TicketStatus;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Subscriber;
use App\Models\Ticket;
use App\Models\TicketComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PortalTicketTest extends TestCase
{
    use BuildsPortal, RefreshDatabase;

    private FakeTicketService $tickets;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->tickets = new FakeTicketService;
        $this->app->instance(TicketService::class, $this->tickets);
    }

    public function test_tickets_are_hidden_while_the_service_is_not_bound(): void
    {
        $this->app->forgetInstance(TicketService::class);
        $this->app->offsetUnset(TicketService::class);
        $this->signIn();

        $this->get($this->url())->assertOk()->assertDontSee($this->url('tickets.index'));
        $this->get($this->url('tickets.index'))->assertNotFound();
        $this->post($this->url('tickets.store'), ['subject' => 'x', 'description' => 'y'])->assertNotFound();
    }

    public function test_subscribers_open_and_reply_to_tickets(): void
    {
        $this->signIn();
        $this->get($this->url())->assertSee($this->url('tickets.index'));
        $this->get($this->url('tickets.index'))->assertOk()->assertSee('You have no support requests yet.');
        $this->get($this->url('tickets.create'))->assertOk();

        $this->post($this->url('tickets.store'), [
            'subject' => 'No internet',
            'description' => 'Down since morning',
            'priority' => 'urgent',
            'assigned_to' => 1,
        ])->assertSessionHasNoErrors();

        $this->assertSame([['attributes' => ['subject' => 'No internet', 'description' => 'Down since morning'], 'source' => 'portal']], $this->tickets->opened);
        $ticket = $this->as($this->account, fn () => Ticket::query()->sole());
        $this->assertSame($this->subscriber->id, $ticket->subscriber_id);

        $this->as($this->account, fn () => $ticket->forceFill(['status' => TicketStatus::Resolved])->save());
        $this->post($this->url('tickets.reply', ['ticket' => $ticket->id]), ['body' => 'Still down'])
            ->assertRedirect($this->url('tickets.show', ['ticket' => $ticket->id]));

        $this->get($this->url('tickets.show', ['ticket' => $ticket->id]))->assertOk()->assertSee('Down since morning')->assertSee('Still down');
        $this->get($this->url('tickets.index'))->assertSee('No internet');

        $sources = $this->as($this->account, fn () => AuditLog::query()->whereIn('action', ['portal.ticket.opened', 'portal.ticket.replied'])->pluck('source'));
        $this->assertCount(2, $sources);
        $this->assertTrue($sources->every(fn ($source) => $source === AuditSource::Portal));
    }

    public function test_tickets_can_use_the_support_categories(): void
    {
        config(['support.tickets.categories' => ['billing' => 'Billing help']]);
        $this->signIn();

        $this->get($this->url('tickets.create'))->assertOk()->assertSee('Billing help');
        $this->post($this->url('tickets.store'), ['subject' => 'a', 'description' => 'b', 'category' => 'unknown'])->assertSessionHasErrors('category');
        $this->post($this->url('tickets.store'), ['subject' => 'a', 'description' => 'b', 'category' => 'billing'])->assertSessionHasNoErrors();

        $this->assertSame('billing', $this->tickets->opened[0]['attributes']['category']);

        $ticket = $this->as($this->account, fn () => Ticket::query()->sole());
        $this->as($this->account, fn () => $ticket->forceFill(['status' => TicketStatus::Closed])->save());
        $this->get($this->url('tickets.show', ['ticket' => $ticket->id]))->assertOk()->assertSee('This request is closed.');
    }

    public function test_internal_comments_are_never_shown(): void
    {
        $ticket = $this->ticket($this->account, $this->subscriber, 'Slow');
        $staff = $this->member();
        $this->as($this->account, function () use ($ticket, $staff) {
            TicketComment::query()->create(['ticket_id' => $ticket->id, 'user_id' => $staff->id, 'is_internal' => false, 'body' => 'We are on it']);
            TicketComment::query()->create(['ticket_id' => $ticket->id, 'user_id' => $staff->id, 'is_internal' => true, 'body' => 'Staff only note']);
        });
        $this->signIn();

        $this->get($this->url('tickets.show', ['ticket' => $ticket->id]))->assertOk()
            ->assertSee('We are on it')
            ->assertDontSee('Staff only note');
    }

    public function test_other_subscribers_tickets_are_not_found(): void
    {
        $rival = $this->workspace('Rival');
        $tickets = [
            $this->ticket($this->account, $this->customer(), 'Neighbour issue'),
            $this->ticket($rival, $this->customer($rival), 'Foreign issue'),
        ];
        $this->signIn();

        foreach ($tickets as $ticket) {
            $this->get($this->url('tickets.show', ['ticket' => $ticket->id]))->assertNotFound();
            $this->post($this->url('tickets.reply', ['ticket' => $ticket->id]), ['body' => 'Hello'])->assertNotFound();
        }

        $this->get($this->url('tickets.index'))->assertDontSee('Neighbour issue')->assertDontSee('Foreign issue');
        $this->assertSame(0, $this->as($this->account, fn () => TicketComment::query()->count()));
    }

    public function test_ticket_validation_errors_are_shown(): void
    {
        $ticket = $this->ticket($this->account, $this->subscriber, 'Slow');
        $this->signIn();

        $this->post($this->url('tickets.store'), [])->assertSessionHasErrors(['subject', 'description']);
        $this->post($this->url('tickets.reply', ['ticket' => $ticket->id]), ['body' => ''])->assertSessionHasErrors('body');

        $this->tickets->refuse = 'Not allowed now.';
        $this->post($this->url('tickets.store'), ['subject' => 'a', 'description' => 'b'])->assertSessionHasErrors(['subject' => 'Not allowed now.']);
        $this->post($this->url('tickets.reply', ['ticket' => $ticket->id]), ['body' => 'c'])->assertSessionHasErrors(['body' => 'Not allowed now.']);
    }

    private function ticket(Account $account, Subscriber $subscriber, string $subject): Ticket
    {
        return $this->as($account, fn () => Ticket::query()->create([
            'subscriber_id' => $subscriber->id,
            'number' => 'TKT-'.$subscriber->id,
            'subject' => $subject,
            'description' => 'Details',
            'source' => 'portal',
        ]));
    }
}
