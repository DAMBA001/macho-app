<?php

namespace Tests\Feature\Messaging;

use App\Contracts\Messenger;
use App\Enums\MessageEvent;
use App\Enums\MessageStatus;
use App\Jobs\Messaging\SendMessage;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\Package;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ComposeTest extends TestCase
{
    use CreatesMessagingAccount, RefreshDatabase;

    private Account $account;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        config(['messaging.africastalking.api_key' => null]);
        $this->account = $this->account();
        $this->owner = $this->member($this->account);
    }

    private function draft(array $ids, string $body = 'Network maintenance tonight.', string $kind = 'manual'): string
    {
        $response = $this->post(route('messages.compose.review'), ['subscriber_ids' => $ids, 'body' => $body, 'kind' => $kind]);
        $response->assertSessionHasNoErrors()->assertRedirect();

        return Str::afterLast($response->headers->get('Location'), '/');
    }

    private function audits(string $action): int
    {
        return app(TenantContext::class)->runAs($this->account, fn () => AuditLog::query()->where('action', $action)->count());
    }

    public function test_the_compose_page_opens_and_preselects_a_subscriber(): void
    {
        $subscriber = $this->subscriber($this->account, ['name' => 'Jane Doe']);

        $this->actingAs($this->owner)->get(route('messages.compose'))
            ->assertOk()
            ->assertViewHas('selected', []);

        $response = $this->get(route('messages.compose', ['subscriber_id' => $subscriber->id]))->assertOk();
        $this->assertSame([$subscriber->id], array_column($response->viewData('selected'), 'id'));
        $response->assertSee('Send credentials')->assertSee('Send payment instructions')->assertDontSee('secret-pass');

        $this->get(route('messages.index'))->assertSee(route('messages.compose'));
        $this->get(route('messages.index', ['subscriber_id' => $subscriber->id]))
            ->assertSee(route('messages.compose', ['subscriber_id' => $subscriber->id]));
        $this->get(route('subscribers.show', $subscriber))
            ->assertSee(route('messages.compose', ['subscriber_id' => $subscriber->id]));
    }

    public function test_subscribers_can_be_searched(): void
    {
        $jane = $this->subscriber($this->account, ['name' => 'Jane Doe', 'phone' => '+256711000111']);
        $this->subscriber($this->account, ['name' => 'Bob Smith', 'phone' => null]);
        $this->subscriber($this->account('Other'), ['name' => 'Jane Foreign']);

        $this->actingAs($this->owner);

        $results = $this->getJson(route('messages.compose.subscribers', ['q' => 'jane']))->assertOk()->json('subscribers');
        $this->assertSame([$jane->id], array_column($results, 'id'));
        $this->assertArrayNotHasKey('access_password', $results[0]);

        $results = $this->getJson(route('messages.compose.subscribers', ['q' => '0711000111']))->json('subscribers');
        $this->assertSame([$jane->id], array_column($results, 'id'));

        $results = $this->getJson(route('messages.compose.subscribers', ['q' => 'bob']))->json('subscribers');
        $this->assertNull($results[0]['phone']);

        $this->assertSame([], $this->getJson(route('messages.compose.subscribers', ['type' => 'hotspot']))->json('subscribers'));
    }

    public function test_review_counts_recipients_and_segments_without_sending(): void
    {
        $a = $this->subscriber($this->account);
        $b = $this->subscriber($this->account);
        $c = $this->subscriber($this->account, ['phone' => null, 'name' => 'No Phone']);

        $this->actingAs($this->owner);
        $draft = $this->draft([$a->id, $b->id, $c->id], str_repeat('a', 200));

        $response = $this->get(route('messages.compose.confirm', $draft))->assertOk()->assertSee('No Phone');
        $review = $response->viewData('review');

        $this->assertCount(2, $review['recipients']);
        $this->assertCount(1, $review['skipped']);
        $this->assertSame(2, $review['segments']);
        $this->assertSame(4, $review['total_segments']);
        $this->assertCount(0, $this->messages($this->account));

        $edit = $this->get(route('messages.compose', ['draft' => $draft]))->assertOk();
        $this->assertCount(3, $edit->viewData('selected'));
        $this->assertSame(str_repeat('a', 200), $edit->viewData('body'));
    }

    public function test_confirmed_messages_are_queued_once(): void
    {
        Queue::fake();
        $a = $this->subscriber($this->account);
        $b = $this->subscriber($this->account);
        $c = $this->subscriber($this->account, ['phone' => null]);

        $this->actingAs($this->owner);
        $draft = $this->draft([$a->id, $b->id, $c->id, $a->id]);

        $this->post(route('messages.compose.send', $draft))
            ->assertRedirect(route('messages.index'))
            ->assertSessionHas('success', '2 messages queued.');
        $this->post(route('messages.compose.send', $draft))
            ->assertRedirect(route('messages.index'))
            ->assertSessionHas('success', 'This message was already sent.');
        $this->get(route('messages.compose.confirm', $draft))->assertRedirect(route('messages.index'));

        $messages = $this->messages($this->account);
        $this->assertCount(2, $messages);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $messages->pluck('subscriber_id')->all());

        foreach ($messages as $message) {
            $this->assertSame('manual', $message->event);
            $this->assertSame('Network maintenance tonight.', $message->body);
            $this->assertSame($this->owner->id, $message->user_id);
            $this->assertSame("compose:{$draft}:{$message->subscriber_id}", $message->dedupe_key);
        }

        Queue::assertPushed(SendMessage::class, 2);
        Queue::assertPushedOn('messaging', SendMessage::class);
        $this->assertSame(1, $this->audits('messaging.manual.sent'));

        $this->post(route('messages.compose.send', $this->draft([$a->id])));
        $this->assertCount(3, $this->messages($this->account));
    }

    public function test_invalid_drafts_are_refused(): void
    {
        config(['messaging.compose.max_recipients' => 2]);
        $ids = [$this->subscriber($this->account)->id, $this->subscriber($this->account)->id, $this->subscriber($this->account)->id];
        $silent = $this->subscriber($this->account, ['phone' => null]);

        $this->actingAs($this->owner);

        $this->post(route('messages.compose.review'), ['body' => 'Hi'])->assertSessionHasErrors('subscriber_ids');
        $this->post(route('messages.compose.review'), ['subscriber_ids' => $ids, 'body' => 'Hi'])->assertSessionHasErrors('subscriber_ids');
        $this->post(route('messages.compose.review'), ['subscriber_ids' => [$silent->id], 'body' => 'Hi'])->assertSessionHasErrors('subscriber_ids');
        $this->post(route('messages.compose.review'), ['subscriber_ids' => [$ids[0]], 'body' => '   '])->assertSessionHasErrors('body');
        $this->post(route('messages.compose.review'), ['subscriber_ids' => [$ids[0]], 'body' => str_repeat('a', 919)])->assertSessionHasErrors('body');
        $this->post(route('messages.compose.review'), ['subscriber_ids' => [$ids[0]], 'kind' => 'expired'])->assertSessionHasErrors('kind');
        $this->post(route('messages.compose.review'), ['subscriber_ids' => [$ids[0], $ids[1]], 'kind' => 'payment_instructions'])->assertSessionHasErrors('subscriber_ids');
        $this->post(route('messages.compose.review'), ['subscriber_ids' => ['abc'], 'body' => 'Hi'])->assertSessionHasErrors('subscriber_ids.0');

        $this->assertCount(0, $this->messages($this->account));
    }

    public function test_a_failed_review_keeps_the_selection(): void
    {
        $subscriber = $this->subscriber($this->account);

        $response = $this->actingAs($this->owner)->followingRedirects()
            ->post(route('messages.compose.review'), ['subscriber_ids' => [$subscriber->id], 'body' => '']);

        $response->assertOk()->assertSee('Enter a message of up to');
        $this->assertSame([$subscriber->id], array_column($response->viewData('selected'), 'id'));
    }

    public function test_sending_is_refused_when_sms_is_off(): void
    {
        $subscriber = $this->subscriber($this->account);
        $this->actingAs($this->owner);
        $draft = $this->draft([$subscriber->id]);

        $this->put(route('messages.provider.update'), ['is_active' => '0']);

        $this->post(route('messages.compose.send', $draft))->assertSessionHasErrors('body');
        $this->post(route('messages.compose.review'), ['subscriber_ids' => [$subscriber->id], 'body' => 'Hi'])->assertSessionHasErrors('body');
        $this->assertCount(0, $this->messages($this->account));
    }

    public function test_credentials_use_the_stored_password(): void
    {
        $subscriber = $this->subscriber($this->account, ['username' => 'jane', 'access_password' => 'p<a>ss&amp;word']);

        $this->actingAs($this->owner);
        $draft = $this->draft([$subscriber->id], '', 'credentials');

        $this->get(route('messages.compose.confirm', $draft))
            ->assertOk()
            ->assertSee('Username: jane Password: ********')
            ->assertDontSee('p<a>ss')
            ->assertSee(route('messages.compose.credentials', $draft));

        $this->post(route('messages.compose.send', $draft))->assertForbidden();
        $this->post(route('messages.compose.credentials', $draft), ['password' => 'injected'])->assertRedirect(route('messages.index'));
        $this->post(route('messages.compose.credentials', $draft));

        $message = $this->messages($this->account)->sole();
        $this->assertSame('credentials', $message->event);
        $this->assertStringContainsString('Password: p<a>ss&amp;word', $message->body);
        $this->assertStringNotContainsString('injected', $message->body);
        $this->assertSame(1, $this->audits('messaging.credentials.sent'));

        $audit = app(TenantContext::class)->runAs($this->account, fn () => AuditLog::query()->get()->toJson());
        $this->assertStringNotContainsString('p<a>ss', $audit);
    }

    public function test_notify_ignores_supplied_passwords(): void
    {
        $subscriber = $this->subscriber($this->account, ['access_password' => 'stored-pass']);
        $this->useTenant($this->account);
        $messenger = app(Messenger::class);

        $subscriber->access_password = 'changed-in-memory';
        $message = $messenger->notify($subscriber, MessageEvent::Credentials, ['password' => 'injected']);
        $this->assertStringContainsString('stored-pass', $message->body);

        MessageTemplate::query()->create(['event' => 'expired', 'body' => 'Hi {{password}}', 'is_enabled' => true]);
        $message = $messenger->notify($subscriber, MessageEvent::Expired, ['password' => 'injected']);
        $this->assertSame('Hi', $message->body);
    }

    public function test_credentials_need_permission_confirmation_and_a_password(): void
    {
        $subscriber = $this->subscriber($this->account);
        $binding = $this->subscriber($this->account, ['access_password' => null]);

        $finance = $this->member($this->account, 'finance');
        $this->actingAs($finance)->get(route('messages.compose', ['subscriber_id' => $subscriber->id]))
            ->assertOk()
            ->assertDontSee('Send credentials')
            ->assertSee('Send payment instructions');
        $this->post(route('messages.compose.review'), ['subscriber_ids' => [$subscriber->id], 'kind' => 'credentials'])->assertForbidden();
        $this->post(route('messages.compose.credentials', (string) Str::uuid()))->assertForbidden();

        $this->actingAs($this->owner);
        $this->post(route('messages.compose.review'), ['subscriber_ids' => [$binding->id], 'kind' => 'credentials'])->assertSessionHasErrors('kind');

        $draft = $this->draft([$subscriber->id], '', 'credentials');
        $this->withoutPasswordConfirmation()
            ->post(route('messages.compose.credentials', $draft))
            ->assertRedirect(route('password.confirm'));

        $this->assertCount(0, $this->messages($this->account));
    }

    public function test_payment_instructions_include_the_package_price(): void
    {
        $package = app(TenantContext::class)->runAs($this->account, fn () => Package::factory()->create(['account_id' => $this->account->id, 'name' => 'Home', 'price_minor' => 75000]));
        $subscriber = $this->subscriber($this->account, ['package_id' => $package->id, 'account_number' => 'AC123']);

        $this->actingAs($this->member($this->account, 'sales'));
        $draft = $this->draft([$subscriber->id], '', 'payment_instructions');
        $this->get(route('messages.compose.confirm', $draft))->assertOk()->assertSee('UGX 75,000');
        $this->post(route('messages.compose.send', $draft))->assertRedirect(route('messages.index'));

        $message = $this->messages($this->account)->sole();
        $this->assertSame('payment_instructions', $message->event);
        $this->assertStringContainsString('UGX 75,000', $message->body);
        $this->assertStringContainsString('AC123', $message->body);
        $this->assertSame(1, $this->audits('messaging.payment_instructions.sent'));
    }

    public function test_disabled_templates_cannot_be_sent(): void
    {
        $subscriber = $this->subscriber($this->account);
        app(TenantContext::class)->runAs($this->account, fn () => MessageTemplate::query()->create(['event' => 'payment_instructions', 'body' => 'Pay', 'is_enabled' => false]));

        $this->actingAs($this->owner)
            ->post(route('messages.compose.review'), ['subscriber_ids' => [$subscriber->id], 'kind' => 'payment_instructions'])
            ->assertSessionHasErrors('kind');
    }

    public function test_compose_routes_need_permission(): void
    {
        $subscriber = $this->subscriber($this->account);
        $this->actingAs($this->owner);
        $draft = $this->draft([$subscriber->id]);

        $this->actingAs($this->member($this->account, 'technician'));
        $this->get(route('messages.compose'))->assertForbidden();
        $this->getJson(route('messages.compose.subscribers'))->assertForbidden();
        $this->post(route('messages.compose.review'), ['subscriber_ids' => [$subscriber->id], 'body' => 'Hi'])->assertForbidden();
        $this->get(route('messages.compose.confirm', $draft))->assertForbidden();
        $this->post(route('messages.compose.send', $draft))->assertForbidden();
        $this->post(route('messages.compose.credentials', $draft))->assertForbidden();

        $this->assertCount(0, $this->messages($this->account));
    }

    public function test_other_accounts_subscribers_and_drafts_are_refused(): void
    {
        $other = $this->account('Other');
        $foreign = $this->subscriber($other, ['name' => 'Foreign Person']);
        $mine = $this->subscriber($this->account);

        $this->actingAs($this->member($other));
        $foreignDraft = $this->draft([$foreign->id]);

        $this->actingAs($this->owner);
        $this->get(route('messages.compose'))->assertOk()->assertDontSee('Foreign Person');
        $this->get(route('messages.compose', ['subscriber_id' => $foreign->id]))->assertSessionHasErrors('subscriber_id');
        $this->post(route('messages.compose.review'), ['subscriber_ids' => [$mine->id, $foreign->id], 'body' => 'Hi'])
            ->assertSessionHasErrors('subscriber_ids');
        $this->post(route('messages.compose.send', $foreignDraft))->assertRedirect(route('messages.compose'));
        $this->assertSame([], $this->get(route('messages.compose', ['draft' => $foreignDraft]))->viewData('selected'));

        $this->assertCount(0, $this->messages($this->account));
        $this->assertCount(0, $this->messages($other));
    }

    public function test_deleted_subscribers_cannot_be_messaged(): void
    {
        $subscriber = $this->subscriber($this->account);
        app(TenantContext::class)->runAs($this->account, fn () => $subscriber->delete());

        $this->actingAs($this->owner)->get(route('messages.compose', ['subscriber_id' => $subscriber->id]))->assertSessionHasErrors('subscriber_id');
        $this->post(route('messages.compose.review'), ['subscriber_ids' => [$subscriber->id], 'body' => 'Hi'])->assertSessionHasErrors('subscriber_ids');
    }

    public function test_voucher_codes_are_hidden_without_permission(): void
    {
        $message = app(TenantContext::class)->runAs($this->account, fn () => Message::query()->create([
            'recipient' => '+256700123456', 'body' => 'Your code is VOUCHER99', 'event' => 'voucher_issued', 'status' => MessageStatus::Sent,
        ]));

        $this->actingAs($this->member($this->account, 'support'));
        $this->get(route('messages.index'))->assertOk()->assertSee('Hidden voucher code')->assertDontSee('VOUCHER99');
        $this->get(route('messages.show', $message))->assertOk()->assertSee('voucher code you cannot view')->assertDontSee('VOUCHER99');

        $this->actingAs($this->owner);
        $this->get(route('messages.index'))->assertSee('VOUCHER99');
        $this->get(route('messages.show', $message))->assertSee('VOUCHER99');
    }

    public function test_new_templates_are_editable(): void
    {
        $this->actingAs($this->owner)->get(route('messages.templates.index'))
            ->assertOk()
            ->assertSee('Invoice issued')
            ->assertSee('Credentials')
            ->assertSee('Payment instructions');

        $this->put(route('messages.templates.update', 'credentials'), ['body' => '{{username}} / {{password}}', 'is_enabled' => '1'])
            ->assertSessionHasNoErrors();
    }
}
