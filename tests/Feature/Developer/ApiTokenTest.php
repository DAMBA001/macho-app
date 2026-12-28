<?php

namespace Tests\Feature\Developer;

use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Services\Developer\ApiAbilities;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiTokenTest extends TestCase
{
    use CreatesDeveloper, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeveloper();
    }

    public function test_staff_create_a_token_that_is_shown_once_and_stored_hashed(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-28 09:00:00', 'UTC'));

        $this->actingAs($this->owner)->get(route('developer.index'))->assertOk()->assertSee('No API tokens yet');
        $this->get(route('developer.tokens.create'))->assertOk()->assertSee('Read subscribers');

        $this->post(route('developer.tokens.store'), [
            'name' => 'Accounting',
            'abilities' => [ApiAbilities::PAYMENTS, ApiAbilities::SUBSCRIBERS],
            'expires_on' => '2027-01-31',
        ])->assertRedirect(route('developer.index'));

        $token = ApiToken::query()->sole();
        $this->assertSame($this->owner->id, (int) $token->user_id);
        $this->assertSame([ApiAbilities::SUBSCRIBERS, ApiAbilities::PAYMENTS], $token->abilities);
        // The end of 31 January in Kampala.
        $this->assertSame('2027-01-31 20:59:59', $token->expires_at->utc()->format('Y-m-d H:i:s'));

        $flash = session('developer.one_time_secret');
        $this->assertStringNotContainsString('macho_', $flash['value']);

        $page = $this->get(route('developer.index'))->assertOk()->assertSee('shown only once');
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $this->assertSame(1, preg_match('/macho_[A-Za-z0-9]{48}/', $page->getContent(), $match));
        $this->assertSame(hash('sha256', $match[0]), $token->token_hash);

        $this->get(route('developer.index'))->assertOk()->assertSee('Accounting')->assertDontSee($match[0]);

        $this->assertSame(1, $this->audited('api_token.created'));
        $this->assertStringNotContainsString($match[0], json_encode(AuditLog::query()->get()->toArray()));
    }

    public function test_tokens_need_a_name_a_read_ability_and_a_future_expiry(): void
    {
        $this->actingAs($this->owner);

        $this->post(route('developer.tokens.store'), ['name' => 'X'])->assertSessionHasErrors('abilities');
        $this->post(route('developer.tokens.store'), ['name' => 'X', 'abilities' => ['payments.write']])->assertSessionHasErrors('abilities.0');
        $this->post(route('developer.tokens.store'), [
            'name' => 'X',
            'abilities' => [ApiAbilities::PACKAGES],
            'expires_on' => now()->subDays(2)->toDateString(),
        ])->assertSessionHasErrors('expires_on');

        $this->assertSame(0, ApiToken::query()->count());

        config(['developer.api.max_tokens' => 1]);
        $this->token();
        $this->post(route('developer.tokens.store'), ['name' => 'Y', 'abilities' => [ApiAbilities::PACKAGES]])->assertSessionHasErrors('name');
    }

    public function test_staff_revoke_a_token(): void
    {
        [$token] = $this->token();

        $this->actingAs($this->owner)->delete(route('developer.tokens.destroy', $token))->assertRedirect(route('developer.index'));

        $this->assertTrue($token->fresh()->isRevoked());
        $this->assertSame(1, $this->audited('api_token.revoked'));
        $this->get(route('developer.index'))->assertSee('Revoked');
    }

    public function test_token_changes_need_a_confirmed_password(): void
    {
        [$token] = $this->token();

        $this->actingAs($this->owner)->withoutPasswordConfirmation();

        $this->get(route('developer.tokens.create'))->assertRedirect(route('password.confirm'));
        $this->post(route('developer.tokens.store'), ['name' => 'X', 'abilities' => [ApiAbilities::PACKAGES]])->assertRedirect(route('password.confirm'));
        $this->delete(route('developer.tokens.destroy', $token))->assertRedirect(route('password.confirm'));

        $this->assertSame(1, ApiToken::query()->count());
        $this->assertFalse($token->fresh()->isRevoked());
    }

    public function test_only_developer_managers_reach_the_developer_pages(): void
    {
        [$token] = $this->token();
        $webhook = $this->webhook();

        $this->get(route('developer.index'))->assertRedirect(route('login'));

        $this->actingAs($this->member('finance'));

        $this->get(route('developer.index'))->assertForbidden();
        $this->get(route('developer.tokens.create'))->assertForbidden();
        $this->post(route('developer.tokens.store'), ['name' => 'X', 'abilities' => [ApiAbilities::PACKAGES]])->assertForbidden();
        $this->delete(route('developer.tokens.destroy', $token))->assertForbidden();
        $this->get(route('developer.webhooks.create'))->assertForbidden();
        $this->post(route('developer.webhooks.store'), [])->assertForbidden();
        $this->get(route('developer.webhooks.show', $webhook))->assertForbidden();
        $this->get(route('developer.webhooks.edit', $webhook))->assertForbidden();
        $this->put(route('developer.webhooks.update', $webhook), [])->assertForbidden();
        $this->post(route('developer.webhooks.pause', $webhook))->assertForbidden();
        $this->post(route('developer.webhooks.resume', $webhook))->assertForbidden();
        $this->post(route('developer.webhooks.rotate', $webhook))->assertForbidden();
        $this->post(route('developer.webhooks.test', $webhook))->assertForbidden();
        $this->delete(route('developer.webhooks.destroy', $webhook))->assertForbidden();

        $this->actingAs($this->member('admin'))->get(route('developer.index'))->assertOk();
    }

    public function test_tokens_from_another_account_are_hidden(): void
    {
        $other = $this->member('owner', $this->makeAccount('Rival'));
        [$foreign] = $this->token(user: $other);
        $this->as($other->account, fn () => $foreign->update(['name' => 'Rival token']));

        $this->actingAs($this->owner)->get(route('developer.index'))->assertOk()->assertDontSee('Rival token');
        $this->delete(route('developer.tokens.destroy', $foreign->id))->assertNotFound();

        $this->assertFalse($this->as($other->account, fn () => $foreign->fresh()->isRevoked()));
    }
}
