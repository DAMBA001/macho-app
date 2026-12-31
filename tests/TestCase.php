<?php

namespace Tests;

use App\Models\Account;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\Security\PasswordConfirmation;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Give every account created by a test a full-featured subscription.
     * Tests of entitlements turn this off.
     */
    protected bool $subscribeNewAccounts = true;

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->subscribeNewAccounts) {
            Account::created(function (Account $account): void {
                $plan = Plan::query()->firstOrCreate(['slug' => 'test_unlimited'], [
                    'name' => 'Test Plan',
                    'max_sites' => 1000,
                    'max_mikrotiks' => 1000,
                    'max_aps' => 10000,
                    'supports_continuous_monitoring' => true,
                    'supports_alerts' => true,
                    'supports_reports' => true,
                    'is_active' => false,
                ]);

                Subscription::query()->create([
                    'account_id' => $account->id,
                    'plan_id' => $plan->id,
                    'status' => 'active',
                ]);
            });
        }
    }

    /**
     * Signed-in test users start with a confirmed password so feature tests
     * can reach sensitive actions. Call withoutPasswordConfirmation() to test the prompt.
     */
    public function actingAs(Authenticatable $user, $guard = null)
    {
        parent::actingAs($user, $guard);

        return $this->withSession([PasswordConfirmation::SESSION_KEY => now()->getTimestamp()]);
    }

    protected function withoutPasswordConfirmation(): static
    {
        $this->startSession();
        $this->app['session']->forget(PasswordConfirmation::SESSION_KEY);

        return $this;
    }
}
