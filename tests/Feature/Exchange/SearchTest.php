<?php

namespace Tests\Feature\Exchange;

use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SearchTest extends TestCase
{
    use CreatesExchange, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpExchange();
    }

    private function search(mixed $q, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->owner)->get(route('search.index', ['q' => $q]));
    }

    private function ids(TestResponse $response, string $group): array
    {
        return $response->viewData('results')[$group]['items']->pluck('id')->all();
    }

    public function test_search_finds_subscribers_payments_and_routers(): void
    {
        $subscriber = $this->subscriber(['name' => 'Kampala Traders', 'access_password' => 'hidden-access']);
        $payment = $this->payment(['subscriber_id' => $subscriber->id, 'receipt_number' => 'RCPT-77']);
        $router = $this->router('Kampala Core');
        $this->subscriber(['name' => 'Someone Else']);

        $response = $this->search('kampala')->assertOk()
            ->assertSee(route('subscribers.show', $subscriber), false)
            ->assertSee(route('payments.show', $payment), false)
            ->assertSee(route('routers.show', $router), false)
            ->assertDontSee('hidden-access')
            ->assertDontSee('router-secret')
            ->assertDontSee('radius-secret');

        $this->assertSame([$subscriber->id], $this->ids($response, 'subscribers'));
        $this->assertSame([$payment->id], $this->ids($response, 'payments'));
        $this->assertSame([$router->id], $this->ids($response, 'routers'));

        $this->assertSame([$payment->id], $this->ids($this->search('rcpt-77'), 'payments'));
        $this->assertSame([$payment->id], $this->ids($this->search($payment->reference), 'payments'));
        $this->assertSame([$router->id], $this->ids($this->search('8.8.4.4'), 'routers'));
    }

    public function test_groups_follow_view_permissions(): void
    {
        $subscriber = $this->subscriber(['name' => 'Shared Name']);
        $this->payment(['subscriber_id' => $subscriber->id]);
        $this->router('Shared Name Router');

        $this->assertSame(['subscribers'], array_keys($this->search('shared', $this->member('sales'))->assertOk()->viewData('results')));
        $this->assertSame(['subscribers', 'payments'], array_keys($this->search('shared', $this->member('finance'))->assertOk()->viewData('results')));
        $this->assertSame(['subscribers', 'routers'], array_keys($this->search('shared', $this->member('viewer'))->assertOk()->viewData('results')));

        $response = $this->search('shared', $this->member('mystery'))->assertOk()->assertSee('Nothing to search');
        $this->assertSame([], $response->viewData('results'));
    }

    public function test_search_stays_inside_the_account(): void
    {
        $other = $this->makeAccount('Other');
        $foreign = $this->subscriber(['name' => 'Foreign Customer'], $other);
        $this->payment(['subscriber_id' => $foreign->id], $other);
        $this->router('Foreign Router', [], $other);

        $response = $this->search('foreign')->assertOk()->assertSee('No results')->assertDontSee('Foreign Customer');

        foreach (['subscribers', 'payments', 'routers'] as $group) {
            $this->assertSame([], $this->ids($response, $group));
        }

        app(TenantContext::class)->set($other);
        $this->assertSame([$foreign->id], $this->ids($this->search('foreign', $this->member('owner', $other)), 'subscribers'));
    }

    public function test_like_wildcards_are_literal(): void
    {
        $literal = $this->subscriber(['name' => 'Discount 50%_off!', 'username' => 'literal']);
        $this->subscriber(['name' => 'Discount 500xoff', 'username' => 'other']);
        $payment = $this->payment(['receipt_number' => 'R_1']);
        $this->payment(['receipt_number' => 'RX1']);
        $router = $this->router('Core_A');
        $this->router('CoreXA');

        $this->assertSame([$literal->id], $this->ids($this->search('50%_off!'), 'subscribers'));
        $this->assertSame([$payment->id], $this->ids($this->search('R_1'), 'payments'));
        $this->assertSame([$router->id], $this->ids($this->search('core_a'), 'routers'));
        $this->assertSame([], $this->ids($this->search('%%%'), 'routers'));
    }

    public function test_results_are_limited(): void
    {
        config(['exchange.search.limit' => 2]);

        foreach (range(1, 3) as $i) {
            $this->subscriber(['name' => "Limited {$i}"]);
        }

        $response = $this->search('limited')->assertOk()->assertSee('See all matching subscribers');

        $this->assertCount(2, $this->ids($response, 'subscribers'));
        $this->assertTrue($response->viewData('results')['subscribers']['more']);
    }

    public function test_empty_and_invalid_searches(): void
    {
        $this->actingAs($this->owner)->get(route('search.index'))->assertOk()->assertSee('Start a search');

        $this->search(['a'])->assertOk()->assertSee('The search field must be a string.');
        $this->search(str_repeat('a', 101))->assertOk()->assertSee('100 characters');
        $this->search("a\0b")->assertOk()->assertSee('cannot be used');
    }

    public function test_guests_and_users_without_an_account_are_refused(): void
    {
        app(TenantContext::class)->set(null);

        $this->get(route('search.index'))->assertRedirect(route('login'));

        $user = User::factory()->create(['account_id' => null, 'role' => 'owner']);
        $this->actingAs($user)->get(route('search.index', ['q' => 'x']))->assertForbidden();
        $this->actingAs($user)->get(route('exports.index'))->assertForbidden();
        $this->actingAs($user)->get(route('exports.subscribers'))->assertForbidden();
    }

    public function test_sidebar_links_to_search(): void
    {
        $this->actingAs($this->owner)->get(route('profile.edit'))
            ->assertSee('action="'.route('search.index').'"', false);
    }
}
