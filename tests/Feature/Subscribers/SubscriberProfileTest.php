<?php

namespace Tests\Feature\Subscribers;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\NetworkSession;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\SubscriberNote;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriberProfileTest extends TestCase
{
    use CreatesSubscriberAccount, RefreshDatabase;

    private Account $account;

    private User $owner;

    private Subscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = $this->account();
        $this->owner = $this->member($this->account);
        $this->useTenant($this->account);
        $this->subscriber = Subscriber::factory()->create();
    }

    private function tab(string $tab, ?Subscriber $subscriber = null): string
    {
        return route('subscribers.show', [$subscriber ?? $this->subscriber, 'tab' => $tab]);
    }

    public function test_each_tab_lists_only_this_subscribers_records(): void
    {
        $router = $this->router($this->account, 'Profile Router');
        $this->useTenant($this->account);
        $other = Subscriber::factory()->create();

        NetworkSession::query()->create([
            'mikrotik_device_id' => $router->id, 'subscriber_id' => $this->subscriber->id, 'session_key' => 'a',
            'acct_session_id' => 'a', 'username' => $this->subscriber->username, 'framed_ip' => '10.0.0.9',
            'started_at' => now()->subHour(), 'last_update_at' => now(), 'download_bytes' => 2_000_000,
        ]);
        Payment::factory()->confirmed()->create(['subscriber_id' => $this->subscriber->id, 'receipt_number' => 'RCPT-MINE']);
        Payment::factory()->confirmed()->create(['subscriber_id' => $other->id, 'receipt_number' => 'RCPT-OTHER']);
        Invoice::factory()->renewal($this->subscriber)->create(['number' => 'INV-MINE']);
        Invoice::factory()->renewal($other)->create(['number' => 'INV-OTHER']);
        Message::query()->create(['subscriber_id' => $this->subscriber->id, 'recipient' => '+256700000001', 'body' => 'Hello from us', 'status' => 'sent']);
        SubscriberNote::query()->create(['subscriber_id' => $this->subscriber->id, 'user_id' => $this->owner->id, 'body' => 'Prefers calls']);

        $this->actingAs($this->owner);

        $this->get(route('subscribers.show', $this->subscriber))->assertOk()
            ->assertViewHas('profile', fn (array $profile) => $profile['active'] === 'sessions'
                && array_keys($profile['tabs']) === ['sessions', 'payments', 'invoices', 'messages', 'notes']
                && $profile['tabs']['payments']['count'] === 1)
            ->assertSee('Profile Router')->assertSee('10.0.0.9')->assertSee('2.0 MB');

        $this->get($this->tab('payments'))->assertOk()->assertSee('RCPT-MINE')->assertDontSee('RCPT-OTHER');
        $this->get($this->tab('invoices'))->assertOk()->assertSee('INV-MINE')->assertDontSee('INV-OTHER');
        $this->get($this->tab('messages'))->assertOk()->assertSee('Hello from us');
        $this->get($this->tab('notes'))->assertOk()->assertSee('Prefers calls')->assertSee($this->owner->name);
    }

    public function test_tabs_follow_permissions(): void
    {
        Payment::factory()->confirmed()->create(['subscriber_id' => $this->subscriber->id, 'receipt_number' => 'RCPT-HIDDEN']);

        $this->actingAs($this->member($this->account, 'viewer'))->get($this->tab('payments'))->assertOk()
            ->assertViewHas('profile', fn (array $profile) => array_keys($profile['tabs']) === ['sessions', 'notes'] && $profile['active'] === 'sessions')
            ->assertDontSee('RCPT-HIDDEN')
            ->assertDontSee('data-profile-tab="payments"', false);

        $this->actingAs($this->member($this->account, 'sales'))->get(route('subscribers.show', [$this->subscriber, 'tab' => ['x']]))->assertOk()
            ->assertViewHas('profile', fn (array $profile) => array_keys($profile['tabs']) === ['messages', 'notes'] && $profile['active'] === 'messages');

        $this->actingAs($this->member($this->account, 'finance'))->get(route('subscribers.show', $this->subscriber))->assertOk()
            ->assertViewHas('profile', fn (array $profile) => array_keys($profile['tabs']) === ['payments', 'invoices', 'messages', 'notes']);
    }

    public function test_hidden_message_bodies_stay_hidden(): void
    {
        Message::query()->create(['subscriber_id' => $this->subscriber->id, 'recipient' => '+256700000001', 'body' => 'Password is hunter2', 'event' => 'credentials', 'status' => 'sent']);
        Message::query()->create(['subscriber_id' => $this->subscriber->id, 'recipient' => '+256700000001', 'body' => 'Code VOUCHER99', 'event' => 'voucher_issued', 'status' => 'sent']);

        $this->actingAs($this->member($this->account, 'sales'))->get($this->tab('messages'))->assertOk()
            ->assertSee('Hidden credentials')->assertSee('Hidden voucher code')
            ->assertDontSee('hunter2')->assertDontSee('VOUCHER99');

        $this->actingAs($this->owner)->get($this->tab('messages'))->assertOk()->assertSee('hunter2')->assertSee('VOUCHER99');
    }

    public function test_tabs_are_paginated(): void
    {
        config(['subscribers.profile.per_page' => 2]);

        foreach (range(1, 3) as $i) {
            SubscriberNote::query()->create(['subscriber_id' => $this->subscriber->id, 'body' => "Note number {$i}"]);
        }

        $this->actingAs($this->owner)->get($this->tab('notes'))->assertOk()
            ->assertSee('Note number 3')->assertDontSee('Note number 1')
            ->assertSee('tab=notes&amp;page=2#profile', false);

        $this->get(route('subscribers.show', [$this->subscriber, 'tab' => 'notes', 'page' => 2]))->assertOk()->assertSee('Note number 1');
        $this->get(route('subscribers.show', [$this->subscriber, 'tab' => 'notes', 'page' => 9]))->assertOk()->assertSee('No more records');
    }

    public function test_staff_can_add_a_note(): void
    {
        $support = $this->member($this->account, 'support');

        $this->actingAs($support)->post(route('subscribers.notes.store', $this->subscriber), ['body' => '  Called about <b>speed</b>  '])
            ->assertRedirect($this->tab('notes').'#profile')
            ->assertSessionHas('success');

        $this->useTenant($this->account);
        $note = SubscriberNote::query()->sole();
        $this->assertSame('Called about <b>speed</b>', $note->body);
        $this->assertSame($support->id, $note->user_id);
        $this->assertSame($this->account->id, $note->account_id);

        $entry = AuditLog::query()->where('action', 'subscriber.note_added')->sole();
        $this->assertSame($this->subscriber->id, $entry->subject_id);
        $this->assertSame($note->id, $entry->context['subscriber_note_id']);

        $this->get($this->tab('notes'))->assertSee('Called about &lt;b&gt;speed&lt;/b&gt;', false);
    }

    public function test_notes_are_validated(): void
    {
        $this->actingAs($this->owner);

        $this->post(route('subscribers.notes.store', $this->subscriber), ['body' => '   '])
            ->assertRedirect($this->tab('notes').'#profile')
            ->assertSessionHasErrors('body', errorBag: 'notes');

        $long = str_repeat('a', 2001);
        $this->followingRedirects()->post(route('subscribers.notes.store', $this->subscriber), ['body' => $long])
            ->assertOk()->assertSee($long)->assertSee('data-profile-panel="notes"', false);

        $this->useTenant($this->account);
        $this->assertSame(0, SubscriberNote::query()->count());
    }

    public function test_adding_notes_needs_update_permission_and_the_same_account(): void
    {
        $this->actingAs($this->member($this->account, 'viewer'));
        $this->get($this->tab('notes'))->assertOk()->assertDontSee('Add note');
        $this->post(route('subscribers.notes.store', $this->subscriber), ['body' => 'Nope'])->assertForbidden();

        $other = $this->account('Rival');
        $foreign = app(TenantContext::class)->runAs($other, fn () => Subscriber::factory()->create());

        $this->actingAs($this->owner)->post(route('subscribers.notes.store', $foreign), ['body' => 'Nope'])->assertNotFound();
        $this->get($this->tab('notes', $foreign))->assertNotFound();

        $this->assertDatabaseCount('subscriber_notes', 0);
    }
}
