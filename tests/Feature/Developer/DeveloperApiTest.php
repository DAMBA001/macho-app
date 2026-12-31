<?php

namespace Tests\Feature\Developer;

use App\Models\Package;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\Subscription;
use App\Services\Developer\ApiAbilities;
use App\Services\Developer\ApiTokens;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DeveloperApiTest extends TestCase
{
    use CreatesDeveloper, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeveloper();
    }

    /** Calls the API with no tenant set, as a real client would. */
    private function api(string $path, ?string $token = null): TestResponse
    {
        $tenant = app(TenantContext::class);
        $tenant->set(null);

        try {
            return $this->get('/api/v1/'.$path, $token === null ? [] : ['Authorization' => 'Bearer '.$token]);
        } finally {
            $tenant->set($this->account);
        }
    }

    public function test_the_api_lists_and_shows_records_with_explicit_fields(): void
    {
        $subscriber = Subscriber::factory()->create(['name' => 'Grace', 'access_password' => 'hidden-pass']);
        $package = Package::query()->findOrFail($subscriber->package_id);
        $payment = Payment::factory()->confirmed()->create([
            'subscriber_id' => $subscriber->id,
            'package_id' => $package->id,
            'provider_reference' => 'gateway-ref',
            'checkout_url' => 'https://pay.example.com/secret-checkout',
            'metadata' => ['note' => 'internal-metadata'],
        ]);

        [$model, $token] = $this->token();

        $cases = [
            'subscribers' => [$subscriber, 'name', 'Grace'],
            'packages' => [$package, 'price_minor', 50000],
            'payments' => [$payment, 'status', 'confirmed'],
        ];

        foreach ($cases as $resource => [$record, $field, $value]) {
            $list = $this->api($resource, $token)->assertOk()
                ->assertJsonPath('data.0.id', $record->id)
                ->assertJsonPath("data.0.{$field}", $value)
                ->assertJsonPath('meta.total', 1);

            $show = $this->api("{$resource}/{$record->id}", $token)->assertOk()
                ->assertJsonPath('data.id', $record->id);

            foreach ([$list, $show] as $response) {
                $body = $response->getContent();

                foreach (['access_password', 'hidden-pass', 'account_id', 'metadata', 'internal-metadata', 'gateway-ref', 'secret-checkout'] as $secret) {
                    $this->assertStringNotContainsString($secret, $body);
                }
            }
        }

        $this->assertNotNull($model->fresh()->last_used_at);
    }

    public function test_lists_are_paginated_and_filterable(): void
    {
        $package = Package::factory()->create();
        Subscriber::factory()->count(3)->create(['package_id' => $package->id]);
        $hotspot = Subscriber::factory()->hotspot()->create();
        [, $token] = $this->token();

        $this->api('subscribers?per_page=3', $token)->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.total', 4);

        $this->api('subscribers?per_page=3&page=2', $token)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('links.next', null);

        $this->api('subscribers?type=hotspot', $token)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $hotspot->id);
        $this->api("subscribers?package_id={$package->id}", $token)->assertOk()->assertJsonCount(3, 'data');

        $this->api('subscribers?per_page=1000', $token)->assertStatus(422)->assertJsonPath('error', 'validation_failed');
        $this->api('payments?created_from=tomorrow', $token)->assertStatus(422);

        Payment::factory()->create();
        $this->api('payments?created_from='.now()->subDay()->toDateString(), $token)->assertOk()->assertJsonCount(1, 'data');
        $this->api('payments?created_to='.now()->subDay()->toDateString(), $token)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_archived_packages_are_left_out_of_lists_but_can_be_read(): void
    {
        $package = Package::factory()->create();
        $package->delete();
        [, $token] = $this->token();

        $this->api('packages', $token)->assertOk()->assertJsonCount(0, 'data');
        $this->api('packages?include_archived=1', $token)->assertOk()->assertJsonCount(1, 'data');
        $this->api("packages/{$package->id}", $token)->assertOk()->assertJsonPath('data.archived', true);
    }

    public function test_a_token_only_reads_its_own_account(): void
    {
        $other = $this->makeAccount('Rival');
        [$subscriber, $payment] = $this->as($other, function () {
            $subscriber = Subscriber::factory()->create();

            return [$subscriber, Payment::factory()->create(['subscriber_id' => $subscriber->id])];
        });

        [, $token] = $this->token();

        foreach (['subscribers' => $subscriber->id, 'packages' => $subscriber->package_id, 'payments' => $payment->id] as $resource => $id) {
            $this->api($resource, $token)->assertOk()->assertJsonCount(0, 'data');
            $this->api("{$resource}/{$id}", $token)->assertNotFound()->assertJsonPath('error', 'not_found');
        }

        $this->api("payments?subscriber_id={$subscriber->id}", $token)->assertStatus(422)->assertJsonValidationErrors('subscriber_id');

        // A signed-in session or an already active tenant from another account changes nothing.
        $this->actingAs($this->member('owner', $other));
        app(TenantContext::class)->set($other);
        $this->get('/api/v1/subscribers', ['Authorization' => 'Bearer '.$token])->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_each_endpoint_needs_its_ability(): void
    {
        [, $token] = $this->token([ApiAbilities::PACKAGES]);

        $this->api('packages', $token)->assertOk();

        foreach (['subscribers', 'subscribers/1', 'payments', 'payments/1'] as $path) {
            $this->api($path, $token)->assertForbidden()->assertJsonPath('error', 'missing_ability');
        }
    }

    public function test_invalid_revoked_and_expired_tokens_are_refused(): void
    {
        $this->api('subscribers')->assertUnauthorized()->assertJsonPath('error', 'unauthenticated');
        $this->api('subscribers', 'macho_'.str_repeat('a', 48))->assertUnauthorized();

        [$revoked, $revokedPlain] = $this->token();
        app(ApiTokens::class)->revoke($revoked);
        $this->api('subscribers', $revokedPlain)->assertUnauthorized();

        [$expired, $expiredPlain] = $this->token();
        $expired->update(['expires_at' => now()->subMinute()]);
        $this->api('subscribers', $expiredPlain)->assertUnauthorized();
    }

    public function test_tokens_stop_working_when_their_owner_loses_access(): void
    {
        $admin = $this->member('admin');
        [, $token] = $this->token(user: $admin);

        $this->api('packages', $token)->assertOk();

        $admin->forceFill(['is_active' => false])->save();
        $this->api('packages', $token)->assertForbidden()->assertJsonPath('error', 'token_disabled');

        $admin->forceFill(['is_active' => true, 'role' => 'finance'])->save();
        $this->api('packages', $token)->assertForbidden()->assertJsonPath('error', 'token_disabled');
    }

    public function test_workspaces_without_platform_access_are_refused(): void
    {
        [, $token] = $this->token();
        Subscription::query()->where('account_id', $this->account->id)->update(['status' => 'cancelled']);

        $this->api('packages', $token)->assertForbidden()->assertJsonPath('error', 'workspace_inactive');
    }

    public function test_requests_are_rate_limited_per_token(): void
    {
        config(['developer.api.rate_limit_per_minute' => 2]);
        [, $first] = $this->token();
        [, $second] = $this->token();

        $this->api('packages', $first)->assertOk()->assertHeader('X-RateLimit-Remaining', '1');
        $this->api('packages', $first)->assertOk();
        $this->api('packages', $first)->assertStatus(429)->assertJsonPath('error', 'rate_limited')->assertHeader('Retry-After');

        $this->api('packages', $second)->assertOk();
    }

    public function test_errors_are_json_and_the_api_is_read_only(): void
    {
        [, $token] = $this->token();
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->api('nothing-here', $token)->assertNotFound()->assertJsonPath('error', 'not_found');
        $this->post('/api/v1/subscribers', [], $headers)->assertStatus(405)->assertJsonPath('error', 'method_not_allowed');
        $this->delete('/api/v1/payments/1', [], $headers)->assertStatus(405);
    }
}
