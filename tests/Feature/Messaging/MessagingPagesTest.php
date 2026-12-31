<?php

namespace Tests\Feature\Messaging;

use App\Contracts\Messenger;
use App\Enums\MessageEvent;
use App\Enums\MessageStatus;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Integration;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class MessagingPagesTest extends TestCase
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

    private function send(Account $account, string $body = 'Hello there', ?string $recipient = null): Message
    {
        return app(TenantContext::class)->runAs($account, fn () => app(Messenger::class)->send($this->sms($recipient ?? '+256700123456', $body)));
    }

    private function audits(string $action): int
    {
        return app(TenantContext::class)->runAs($this->account, fn () => AuditLog::query()->where('action', $action)->count());
    }

    public function test_every_staff_route_is_guarded(): void
    {
        $routes = collect(Route::getRoutes())->filter(fn ($route) => str_starts_with((string) $route->getName(), 'messages.'));

        $this->assertNotEmpty($routes);

        foreach ($routes as $route) {
            $this->assertTrue(collect($route->gatherMiddleware())->contains(fn ($m) => str_starts_with($m, 'can:')), $route->getName());
        }

        $this->assertSame('/messages', route('messages.index', [], false));
    }

    public function test_the_delivery_log_lists_and_filters_messages(): void
    {
        $subscriber = $this->subscriber($this->account, ['name' => 'Jane Doe']);
        app(TenantContext::class)->runAs($this->account, fn () => app(Messenger::class)->notify($subscriber, MessageEvent::Expired));
        $this->send($this->account, 'Manual note', '+256711000111');

        $this->actingAs($this->owner)->get(route('messages.index'))
            ->assertOk()
            ->assertSee('Jane Doe')
            ->assertSee('Manual note')
            ->assertSee('Simulated SMS')
            ->assertSee('data-sms-mode="simulator"', false);

        $this->get(route('messages.index', ['event' => 'expired']))->assertSee('Jane Doe')->assertDontSee('Manual note');
        $this->get(route('messages.index', ['q' => 'jane']))->assertSee('Jane Doe')->assertDontSee('Manual note');
        $this->get(route('messages.index', ['q' => '0711000111']))->assertSee('Manual note')->assertDontSee('Jane Doe');
        $this->get(route('messages.index', ['subscriber_id' => $subscriber->id]))->assertSee('Jane Doe')->assertDontSee('Manual note');
        $this->get(route('messages.index', ['status' => 'failed']))->assertSee('No matching messages');
    }

    public function test_the_empty_log_and_detail_page_render(): void
    {
        $this->actingAs($this->owner)->get(route('messages.index'))->assertOk()->assertSee('No messages yet');

        $message = $this->send($this->account, '<script>alert(1)</script>');

        $this->get(route('messages.show', $message))
            ->assertOk()
            ->assertSee('Simulated message')
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_credential_messages_are_hidden_without_permission(): void
    {
        $message = app(TenantContext::class)->runAs($this->account, fn () => Message::query()->create([
            'recipient' => '+256700123456', 'body' => 'Password is hunter2', 'event' => 'credentials', 'status' => MessageStatus::Sent,
        ]));

        $this->actingAs($this->member($this->account, 'sales'))->get(route('messages.index'))->assertOk()->assertDontSee('hunter2');
        $this->get(route('messages.show', $message))->assertOk()->assertDontSee('hunter2');
        $this->actingAs($this->owner)->get(route('messages.show', $message))->assertSee('hunter2');
    }

    public function test_roles_without_permission_are_refused(): void
    {
        $viewer = $this->member($this->account, 'viewer');
        $message = $this->send($this->account);

        $this->actingAs($viewer)->get(route('messages.index'))->assertForbidden();
        $this->get(route('messages.show', $message))->assertForbidden();
        $this->get(route('messages.templates.index'))->assertForbidden();
        $this->put(route('messages.templates.update', 'expired'), ['body' => 'x'])->assertForbidden();
        $this->put(route('messages.reminders.update'), ['reminder_hours' => 3])->assertForbidden();

        $support = $this->member($this->account, 'support');
        $this->actingAs($support)->get(route('messages.index'))->assertOk()->assertDontSee(route('messages.provider.edit'));
        $this->get(route('messages.provider.edit'))->assertForbidden();
        $this->put(route('messages.provider.update'), ['is_active' => 1])->assertForbidden();
        $this->post(route('messages.provider.test'), ['recipient' => '+256700123456'])->assertForbidden();
    }

    public function test_messages_of_another_account_are_hidden(): void
    {
        $other = $this->account('Other');
        $foreign = $this->send($other, 'Foreign secret text');
        $foreignSubscriber = $this->subscriber($other);

        $this->actingAs($this->owner)->get(route('messages.index'))->assertOk()->assertDontSee('Foreign secret text');
        $this->get(route('messages.show', $foreign))->assertNotFound();
        $this->get(route('messages.index', ['subscriber_id' => $foreignSubscriber->id]))->assertSessionHasErrors('subscriber_id');
    }

    public function test_templates_can_be_edited_and_switched_off(): void
    {
        $other = $this->account('Other');

        $this->actingAs($this->owner)->get(route('messages.templates.index'))
            ->assertOk()
            ->assertSee('Payment received')
            ->assertSee('Voucher issued')
            ->assertSee('Expiry reminder')
            ->assertSee('{{name}}');

        $this->put(route('messages.templates.update', 'expired'), ['body' => 'Sorry {{name}}', 'is_enabled' => '0'])
            ->assertRedirect();

        $this->useTenant($this->account);
        $template = MessageTemplate::query()->sole();
        $this->assertSame('Sorry {{name}}', $template->body);
        $this->assertFalse($template->is_enabled);
        $this->assertSame(1, $this->audits('messaging.template.updated'));

        $this->useTenant($other);
        $this->assertSame(0, MessageTemplate::query()->count());
    }

    public function test_unknown_template_variables_are_rejected(): void
    {
        $this->actingAs($this->owner)->from(route('messages.templates.index'))
            ->put(route('messages.templates.update', 'expired'), ['body' => 'Hi {{password}}', 'is_enabled' => '1'])
            ->assertSessionHasErrors('body', null, 'expired');

        $this->get(route('messages.templates.index'))->assertOk();
        $this->put(route('messages.templates.update', 'welcome'), ['body' => 'Hi'])->assertNotFound();
    }

    public function test_reminder_timing_is_saved_on_the_account(): void
    {
        $this->account->update(['settings' => ['invoice_prefix' => 'INV']]);

        $this->actingAs($this->owner)->put(route('messages.reminders.update'), ['reminder_hours' => 12])->assertRedirect();

        $account = $this->account->fresh();
        $this->assertSame(12, $account->setting('reminder_hours'));
        $this->assertSame('INV', $account->setting('invoice_prefix'));
        $this->assertSame(1, $this->audits('messaging.reminders.updated'));

        $this->put(route('messages.reminders.update'), ['reminder_hours' => -1])->assertSessionHasErrors('reminder_hours', null, 'reminders');
    }

    public function test_provider_settings_require_reconfirmation(): void
    {
        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->get(route('messages.provider.edit'))->assertRedirect(route('password.confirm'));
        $this->put(route('messages.provider.update'), ['is_active' => 1, 'api_key' => 'abcdefgh123'])->assertRedirect(route('password.confirm'));
        $this->post(route('messages.provider.test'), ['recipient' => '+256700123456'])->assertRedirect(route('password.confirm'));

        $this->assertSame(0, DB::table('integrations')->count());
    }

    public function test_provider_credentials_are_stored_encrypted_and_kept_hidden(): void
    {
        $this->actingAs($this->owner)->put(route('messages.provider.update'), [
            'is_active' => '1', 'username' => 'sandbox', 'api_key' => 'super-secret-key', 'sender_id' => 'ACME',
        ])->assertRedirect(route('messages.provider.edit'));

        $raw = DB::table('integrations')->value('credentials');
        $this->assertStringNotContainsString('super-secret-key', $raw);

        $this->get(route('messages.provider.edit'))
            ->assertOk()
            ->assertDontSee('super-secret-key')
            ->assertSee('data-sms-mode="africastalking"', false)
            ->assertSee('/api/callbacks/messaging/', false);

        $this->put(route('messages.provider.update'), ['is_active' => '1', 'username' => 'sandbox', 'api_key' => '', 'sender_id' => 'ACME']);

        $this->useTenant($this->account);
        $this->assertSame('super-secret-key', Integration::query()->sole()->credentials['api_key']);
        $this->assertStringNotContainsString('super-secret-key', AuditLog::query()->get()->toJson());
        $this->assertSame(1, $this->audits('messaging.provider.updated'));

        $this->put(route('messages.provider.update'), ['is_active' => '1', 'clear_credentials' => '1']);
        $this->assertNull(Integration::query()->sole()->credentials);
    }

    public function test_invalid_provider_input_does_not_flash_the_key(): void
    {
        $this->actingAs($this->owner)->from(route('messages.provider.edit'))
            ->put(route('messages.provider.update'), ['is_active' => '1', 'api_key' => 'super-secret-key', 'sender_id' => str_repeat('A', 20)])
            ->assertSessionHasErrors('sender_id')
            ->assertSessionMissing('_old_input.api_key');
    }

    public function test_a_test_message_is_sent_and_audited(): void
    {
        $this->actingAs($this->owner)->post(route('messages.provider.test'), ['recipient' => '0700123456'])
            ->assertRedirect(route('messages.provider.edit'))
            ->assertSessionHas('success');

        $message = $this->messages($this->account)->sole();
        $this->assertSame('+256700123456', $message->recipient);
        $this->assertSame($this->owner->id, $message->user_id);
        $this->assertTrue($message->isSimulated());
        $this->assertSame(1, $this->audits('messaging.test_sent'));

        $this->post(route('messages.provider.test'), ['recipient' => 'nope'])->assertSessionHasErrors('recipient');
    }

    public function test_switching_sms_off_blocks_test_sends(): void
    {
        $this->actingAs($this->owner)->put(route('messages.provider.update'), ['is_active' => '0']);

        $this->post(route('messages.provider.test'), ['recipient' => '+256700123456'])->assertSessionHasErrors('recipient');
        $this->get(route('messages.index'))->assertSee('data-sms-mode="off"', false);
    }
}
