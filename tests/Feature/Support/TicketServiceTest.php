<?php

namespace Tests\Feature\Support;

use App\Contracts\TicketService;
use App\Enums\AuditSource;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\AuditLog;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Services\Support\TicketManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TicketServiceTest extends TestCase
{
    use CreatesSupport, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupport();
    }

    public function test_the_contract_is_bound(): void
    {
        $this->assertTrue(app()->bound(TicketService::class));
        $this->assertInstanceOf(TicketManager::class, $this->tickets());
    }

    public function test_console_tickets_are_numbered_per_account(): void
    {
        $subscriber = $this->subscriber();
        $due = now()->addDays(2)->startOfMinute();

        $ticket = $this->tickets()->open([
            'subject' => ' No internet ',
            'description' => 'Down since morning',
            'category' => 'Connectivity',
            'priority' => 'high',
            'assigned_to' => $this->owner->id,
            'due_at' => $due,
        ], $subscriber);

        $this->assertSame('TKT-000001', $ticket->number);
        $this->assertSame('No internet', $ticket->subject);
        $this->assertSame('connectivity', $ticket->category);
        $this->assertSame(TicketPriority::High, $ticket->priority);
        $this->assertSame(TicketStatus::Open, $ticket->status);
        $this->assertSame($this->owner->id, (int) $ticket->assigned_to);
        $this->assertTrue($ticket->due_at->equalTo($due));
        $this->assertSame('console', $ticket->source);
        $this->assertSame(1, $this->audited('ticket.opened'));

        $this->assertSame('TKT-000002', $this->tickets()->open(['subject' => 'Second'])->number);

        $other = $this->makeAccount('Other');
        $this->assertSame('TKT-000001', $this->as($other, fn () => $this->tickets()->open(['subject' => 'Theirs']))->number);
    }

    public function test_other_sources_ignore_staff_fields(): void
    {
        $this->freezeSecond();
        $subscriber = $this->subscriber();

        $ticket = $this->tickets()->open([
            'subject' => 'Slow speeds',
            'description' => 'Evenings are slow',
            'category' => 'Wi-Fi coverage',
            'priority' => 'urgent',
            'assigned_to' => $this->owner->id,
            'due_at' => now()->addYear(),
            'status' => 'closed',
        ], $subscriber, 'portal');

        $this->assertSame('portal', $ticket->source);
        $this->assertSame('Wi-Fi coverage', $ticket->category);
        $this->assertSame(TicketPriority::Normal, $ticket->priority);
        $this->assertSame(TicketStatus::Open, $ticket->status);
        $this->assertNull($ticket->assigned_to);
        $this->assertTrue($ticket->due_at->equalTo(now()->addHours(24)));
        $this->assertSame(AuditSource::Portal, AuditLog::query()->where('action', 'ticket.opened')->first()->source);

        $this->assertInvalid('subscriber_id', fn () => $this->tickets()->open(['subject' => 'Anonymous'], null, 'portal'));
    }

    public function test_invalid_input_is_reported_as_validation_errors(): void
    {
        $other = $this->makeAccount('Other');
        $inactive = $this->member('support');
        $inactive->forceFill(['is_active' => false])->save();
        $deleted = $this->subscriber();
        $deleted->delete();

        $this->assertInvalid('subject', fn () => $this->tickets()->open(['subject' => '  ']));
        $this->assertInvalid('subject', fn () => $this->tickets()->open(['subject' => ['array']]));
        $this->assertInvalid('category', fn () => $this->tickets()->open(['subject' => 'A', 'category' => str_repeat('x', 33)]));
        $this->assertInvalid('priority', fn () => $this->tickets()->open(['subject' => 'A', 'priority' => 'whenever']));
        $this->assertInvalid('due_at', fn () => $this->tickets()->open(['subject' => 'A', 'due_at' => 'soon']));
        $this->assertInvalid('assigned_to', fn () => $this->tickets()->open(['subject' => 'A', 'assigned_to' => $this->member('owner', $other)->id]));
        $this->assertInvalid('assigned_to', fn () => $this->tickets()->open(['subject' => 'A', 'assigned_to' => $inactive->id]));
        $this->assertInvalid('subscriber_id', fn () => $this->tickets()->open(['subject' => 'A'], $this->subscriber([], $other)));
        $this->assertInvalid('subscriber_id', fn () => $this->tickets()->open(['subject' => 'A'], $deleted));
        $this->assertInvalid('source', fn () => $this->tickets()->open(['subject' => 'A'], null, 'Not valid'));

        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_subscriber_replies_are_public_and_reopen_resolved_tickets(): void
    {
        $subscriber = $this->subscriber();
        $ticket = Ticket::factory()->forSubscriber($subscriber)->resolved()->create();

        $comment = $this->tickets()->replyAsSubscriber($ticket, $subscriber, ' Still broken ');

        $this->assertFalse($comment->is_internal);
        $this->assertSame('Still broken', $comment->body);
        $this->assertSame($subscriber->id, (int) $comment->subscriber_id);
        $this->assertNull($comment->user_id);

        $ticket->refresh();
        $this->assertSame(TicketStatus::Open, $ticket->status);
        $this->assertNull($ticket->resolved_at);
        $this->assertSame(AuditSource::Portal, AuditLog::query()->where('action', 'ticket.subscriber_replied')->first()->source);
    }

    public function test_subscriber_replies_are_limited_to_their_own_tickets(): void
    {
        $subscriber = $this->subscriber();
        $ticket = $this->ticket(['subscriber_id' => $subscriber->id]);

        $this->assertInvalid('ticket', fn () => $this->tickets()->replyAsSubscriber($ticket, $this->subscriber(), 'Hi'));
        $this->assertInvalid('ticket', fn () => $this->tickets()->replyAsSubscriber($this->ticket(), $subscriber, 'Hi'));
        $this->assertInvalid('ticket', fn () => $this->tickets()->replyAsSubscriber($this->ticket([], $this->makeAccount('Other')), $subscriber, 'Hi'));
        $this->assertInvalid('body', fn () => $this->tickets()->replyAsSubscriber($ticket, $subscriber, ' '));

        $ticket->update(['status' => TicketStatus::Closed]);
        $this->assertInvalid('body', fn () => $this->tickets()->replyAsSubscriber($ticket, $subscriber, 'Hi'));

        $this->assertSame(0, TicketComment::query()->count());
    }

    public function test_public_comments_exclude_internal_notes(): void
    {
        $ticket = $this->ticket();
        $manager = app(TicketManager::class);

        $manager->comment($ticket, $this->owner, 'Visible', false);
        $manager->comment($ticket, $this->owner, 'Hidden', true);

        $this->assertSame(['Visible'], $ticket->publicComments()->pluck('body')->all());
        $this->assertSame(['Visible'], TicketComment::query()->visibleToSubscriber()->pluck('body')->all());
        $this->assertSame(2, $this->audited('ticket.commented'));
    }

    public function test_deleted_subscribers_stay_on_relations(): void
    {
        $subscriber = $this->subscriber();
        $ticket = $this->ticket(['subscriber_id' => $subscriber->id]);
        $comment = $this->tickets()->replyAsSubscriber($ticket, $subscriber, 'Hello');
        $lead = $this->lead(['subscriber_id' => $subscriber->id]);

        $subscriber->delete();

        $this->assertTrue($ticket->fresh()->subscriber->trashed());
        $this->assertTrue($comment->fresh()->subscriber->trashed());
        $this->assertTrue($lead->fresh()->subscriber->trashed());
    }
}
