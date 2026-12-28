<?php

namespace Tests;

use App\Models\Account;
use App\Models\Plan;
use App\Models\Subscription;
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
}
