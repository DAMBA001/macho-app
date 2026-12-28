<?php

namespace App\Services;

use App\Models\AccessPoint;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Plan;
use App\Models\Site;
use App\Models\Subscription;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Database\Seeders\PlanSeeder;

class PlanLimitService
{
    public const FEATURES = [
        'continuous_monitoring' => 'supports_continuous_monitoring',
        'alerts' => 'supports_alerts',
        'reports' => 'supports_reports',
    ];

    public function limitSummary(Account $account): array
    {
        $subscription = $this->currentSubscription($account);
        $state = $this->state($account, $subscription);
        $plan = $state['allowed'] ? $subscription->plan : null;

        [$sitesUsed, $mikrotiksUsed, $apsUsed] = app(TenantContext::class)->runAs($account, fn () => [
            Site::where('account_id', $account->id)->count(),
            MikrotikDevice::where('account_id', $account->id)->count(),
            AccessPoint::where('account_id', $account->id)->where('confirmed', true)->count(),
        ]);

        $sites = $this->usage('sites', $sitesUsed, $plan?->max_sites);
        $mikrotiks = $this->usage('MikroTik gateways', $mikrotiksUsed, $plan?->max_mikrotiks);
        $aps = $this->usage('confirmed APs', $apsUsed, $plan?->max_aps);
        $features = array_map(fn (string $flag) => (bool) ($plan?->{$flag} ?? false), self::FEATURES);

        return [
            'subscription' => $subscription,
            'subscription_status' => $state['status'],
            'has_access' => $state['allowed'],
            'access_message' => $state['message'],
            'expires_at' => $subscription ? $this->expiresAt($subscription) : null,
            'plan' => $plan,
            'plan_name' => $plan?->name ?? 'No Plan',
            'sites' => $sites,
            'mikrotiks' => $mikrotiks,
            'aps' => $aps,
            'features' => $features,
            'upgrade_recommendation' => $state['allowed']
                ? $this->upgradeRecommendation($plan?->slug, [
                    'sites' => $sites['warning'],
                    'mikrotiks' => $mikrotiks['warning'],
                    'aps' => $aps['warning'],
                ], $features['continuous_monitoring'], $features['reports'])
                : 'Contact sales to activate a plan for this account.',
        ];
    }

    public function hasAccess(?Account $account): bool
    {
        return $this->activePlan($account) !== null;
    }

    public function accessMessage(Account $account): ?string
    {
        return $this->state($account, $this->currentSubscription($account))['message'];
    }

    public function allows(?Account $account, string $feature): bool
    {
        $flag = self::FEATURES[$feature] ?? null;

        return $flag !== null && (bool) ($this->activePlan($account)?->{$flag} ?? false);
    }

    public function allowsForAccountId(int $accountId, string $feature): bool
    {
        return $this->allows(Account::query()->find($accountId), $feature);
    }

    public function canCreateSite(Account $account): bool
    {
        $plan = $this->activePlan($account);

        return $plan !== null && $this->isBelowLimit(
            $this->count($account, Site::class),
            (int) $plan->max_sites
        );
    }

    public function canCreateMikrotik(Account $account): bool
    {
        $plan = $this->activePlan($account);

        return $plan !== null && $this->isBelowLimit(
            $this->count($account, MikrotikDevice::class),
            (int) $plan->max_mikrotiks
        );
    }

    public function canConfirmAp(Account $account): bool
    {
        $plan = $this->activePlan($account);

        return $plan !== null && $this->isBelowLimit(
            $this->count($account, AccessPoint::class, ['confirmed' => true]),
            (int) $plan->max_aps
        );
    }

    public function canUseContinuousMonitoring(Account $account): bool
    {
        return $this->allows($account, 'continuous_monitoring');
    }

    public function canUseAlerts(Account $account): bool
    {
        return $this->allows($account, 'alerts');
    }

    public function canUseReports(Account $account): bool
    {
        return $this->allows($account, 'reports');
    }

    /**
     * Give a newly registered account its trial when registration did not.
     */
    public function ensureTrial(Account $account): void
    {
        $existing = $this->currentSubscription($account);

        if ($existing) {
            if ($existing->status === 'trial' && $existing->ends_at === null) {
                $existing->update(['ends_at' => $this->expiresAt($existing)]);
            }

            return;
        }

        $plan = Plan::query()->where('slug', 'starter')->first();

        if (! $plan) {
            (new PlanSeeder)->run();
            $plan = Plan::query()->where('slug', 'starter')->firstOrFail();
        }

        $endsAt = now()->addDays($this->trialDays());

        Subscription::query()->create([
            'account_id' => $account->id,
            'plan_id' => $plan->id,
            'status' => 'trial',
            'starts_at' => now(),
            'renews_at' => $endsAt,
            'ends_at' => $endsAt,
        ]);
    }

    public function expiresAt(Subscription $subscription): ?CarbonInterface
    {
        if ($subscription->status !== 'trial') {
            return $subscription->ends_at;
        }

        $ends = collect([$subscription->ends_at, $subscription->renews_at])->filter();

        if ($ends->isNotEmpty()) {
            return $ends->sortBy(fn (CarbonInterface $date) => $date->getTimestamp())->first();
        }

        $started = $subscription->starts_at ?? $subscription->created_at ?? now();

        return $started->copy()->addDays($this->trialDays());
    }

    private function activePlan(?Account $account): ?Plan
    {
        if (! $account) {
            return null;
        }

        $subscription = $this->currentSubscription($account);

        return $this->state($account, $subscription)['allowed'] ? $subscription->plan : null;
    }

    private function currentSubscription(Account $account): ?Subscription
    {
        return app(TenantContext::class)->runAs($account, fn () => Subscription::query()
            ->where('account_id', $account->id)
            ->with('plan')
            ->latest('id')
            ->first());
    }

    /** @return array{allowed: bool, status: string, message: ?string} */
    private function state(Account $account, ?Subscription $subscription): array
    {
        $deny = fn (string $status, string $message) => ['allowed' => false, 'status' => $status, 'message' => $message];

        if (in_array($account->status, ['suspended', 'cancelled'], true)) {
            return $deny($account->status, "This account is {$account->status}. Contact support to restore access.");
        }

        if (! $subscription || ! $subscription->plan) {
            return $deny('none', 'This account has no subscription. Contact sales to activate a plan.');
        }

        if (! in_array($subscription->status, ['active', 'trial'], true)) {
            return $deny((string) $subscription->status, 'This subscription is no longer active. Contact sales to renew it.');
        }

        if ($subscription->starts_at?->isFuture()) {
            return $deny('pending', 'This subscription has not started yet.');
        }

        $expiresAt = $this->expiresAt($subscription);

        if ($expiresAt && $expiresAt->lte(now())) {
            return $subscription->status === 'trial'
                ? $deny('expired', 'Your trial has ended. Contact sales to activate a plan.')
                : $deny('expired', 'This subscription has expired. Contact sales to renew it.');
        }

        return ['allowed' => true, 'status' => $subscription->status, 'message' => null];
    }

    private function count(Account $account, string $model, array $where = []): int
    {
        return app(TenantContext::class)->runAs($account, fn () => $model::query()
            ->where('account_id', $account->id)
            ->where($where)
            ->count());
    }

    private function trialDays(): int
    {
        return max(1, (int) config('monitoring.trial_days', 30));
    }

    private function usage(string $label, int $used, mixed $max): array
    {
        $limit = $max === null ? 0 : (int) $max;

        return [
            'used' => $used,
            'max' => $limit,
            'remaining' => max(0, $limit - $used),
            'percentage' => $this->percentage($used, $limit),
            'warning' => $this->usageWarning($label, $used, $limit),
        ];
    }

    private function isBelowLimit(int $used, int $max): bool
    {
        return $used < $max;
    }

    private function percentage(int $used, int $max): int
    {
        if ($max <= 0) {
            return 0;
        }

        return min(100, (int) round(($used / $max) * 100));
    }

    private function usageWarning(string $label, int $used, int $max): ?string
    {
        if ($max <= 0) {
            return null;
        }

        if ($used >= $max) {
            return "You have reached the {$label} limit for this plan.";
        }

        if (($used / $max) >= 0.8) {
            return "You are close to the {$label} limit for this plan.";
        }

        return null;
    }

    private function upgradeRecommendation(?string $slug, array $warnings, bool $hasMonitoring, bool $hasReports): string
    {
        $activeWarnings = array_filter($warnings);

        if (! empty($activeWarnings)) {
            return match ($slug) {
                'starter' => 'Growth ISP is the next step when one site, one gateway, or Starter AP capacity is no longer enough.',
                'growth' => 'Pro ISP is the next step for more sites, more gateways, larger AP inventory, and full reporting.',
                default => 'Contact sales if this account is approaching plan capacity.',
            };
        }

        if (! $hasMonitoring) {
            return 'Upgrade to Growth ISP when you need continuous monitoring and alerts after the first safe scan.';
        }

        if (! $hasReports) {
            return 'Upgrade to Pro ISP when management reports become part of your operations workflow.';
        }

        return 'Your current plan has room for the visible account usage.';
    }
}
