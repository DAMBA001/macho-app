<?php

namespace Tests\Feature\Workspace;

use App\Models\Account;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Workspace\WorkspaceSlug;
use DateTimeZone;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    protected bool $subscribeNewAccounts = false;

    public function test_registration_form_offers_countries(): void
    {
        $this->get('/register')
            ->assertOk()
            ->assertSee('name="country_code"', false)
            ->assertSee('Kenya');
    }

    public function test_country_sets_regional_defaults_and_keeps_verification_and_trial(): void
    {
        Notification::fake();
        Plan::query()->create(['slug' => 'starter', 'name' => 'Starter', 'max_sites' => 1, 'max_mikrotiks' => 1, 'max_aps' => 10]);

        $this->post('/register', $this->payload(['country_code' => 'KE']))
            ->assertRedirect(route('dashboard', absolute: false));

        $account = Account::query()->sole();
        $this->assertSame('KE', $account->country_code);
        $this->assertSame('Kenya', $account->country);
        $this->assertSame('Africa/Nairobi', $account->timezone);
        $this->assertSame('KES', $account->currency);
        $this->assertSame('nile-net', $account->slug);

        $user = User::query()->sole();
        $this->assertFalse($user->hasVerifiedEmail());
        Notification::assertSentTo($user, VerifyEmail::class);
        $this->assertSame('trial', Subscription::query()->where('account_id', $account->id)->sole()->status);
    }

    public function test_unknown_or_empty_countries_are_rejected(): void
    {
        $this->post('/register', $this->payload(['country_code' => 'XX']))->assertSessionHasErrors('country_code');
        $this->post('/register', $this->payload(['country_code' => '']))->assertSessionHasErrors('country_code');

        $this->assertSame(0, Account::query()->count());
    }

    public function test_omitted_country_uses_the_default(): void
    {
        $this->post('/register', $this->payload());

        $account = Account::query()->sole();
        $this->assertSame('UG', $account->country_code);
        $this->assertSame('UGX', $account->currency);
    }

    public function test_registration_stays_throttled(): void
    {
        config(['security.registration.per_minute' => 1]);

        $this->post('/register', $this->payload(['country_code' => 'XX']));
        $this->postJson('/register', $this->payload(['country_code' => 'UG']))->assertStatus(429);
    }

    public function test_slugs_are_unique_and_fit_the_column(): void
    {
        $this->workspace('Nile Net');

        $this->post('/register', $this->payload(['country_code' => 'UG']));
        $this->assertDatabaseHas('accounts', ['slug' => 'nile-net-2']);

        $slugs = new WorkspaceSlug;
        $long = str_repeat('a', 100);
        $this->workspace($long);
        $this->assertSame(63, strlen($slugs->generate($long)));
        $this->assertSame('workspace', $slugs->generate('!!!'));
    }

    public function test_migration_backfills_missing_slugs(): void
    {
        $kept = $this->workspace('Kept', ['slug' => 'custom']);
        $first = $this->workspace('Same Name');
        $second = $this->workspace('Same Name');
        DB::table('accounts')->whereIn('id', [$first->id, $second->id])->update(['slug' => null]);

        (require database_path('migrations/2026_12_29_010001_backfill_account_slugs.php'))->up();

        $this->assertSame('custom', $kept->fresh()->slug);
        $this->assertSame('same-name', $first->fresh()->slug);
        $this->assertSame('same-name-2', $second->fresh()->slug);
    }

    public function test_every_country_has_a_valid_timezone_and_currency(): void
    {
        $zones = DateTimeZone::listIdentifiers();

        foreach (config('workspace.countries') as $code => $country) {
            $this->assertMatchesRegularExpression('/^[A-Z]{2}$/', $code);
            $this->assertContains($country['timezone'], $zones, $code);
            $this->assertMatchesRegularExpression('/^[A-Z]{3}$/', $country['currency'], $code);
        }
    }

    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'Owner',
            'company_name' => 'Nile Net',
            'email' => 'owner@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            ...$overrides,
        ];
    }
}
