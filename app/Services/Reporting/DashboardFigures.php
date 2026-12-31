<?php

namespace App\Services\Reporting;

use App\Enums\Permission;
use App\Models\Account;
use App\Models\User;
use Illuminate\Support\Facades\Route;

class DashboardFigures
{
    public const GATE = 'reporting.dashboard';

    public function __construct(
        private readonly ReportingWorkspace $workspace,
        private readonly ReportQueries $queries,
    ) {}

    public static function visibleTo(?User $user): bool
    {
        if ($user === null || $user->account_id === null) {
            return false;
        }

        return $user->can(Permission::RevenueView->value)
            || $user->can(Permission::SubscribersView->value)
            || $user->can(Permission::SessionsView->value);
    }

    /**
     * The figures this user may see, keyed by name.
     *
     * @return array<string, array{label: string, value: int, formatted: string, hint: string, href: string|null}>
     */
    public function for(User $user): array
    {
        $account = $this->workspace->account();
        $figures = [];

        if ($user->can(Permission::RevenueView->value)) {
            $revenue = $this->queries->revenueToDate();
            $href = $this->link($user, 'analytics.index', Permission::ReportsView)
                ?? $this->link($user, 'payments.index', Permission::PaymentsView);
            $now = ReportingWorkspace::now($account);

            $figures['revenue_today'] = $this->money('Revenue today', $revenue['today'], $account, $now->format('j M Y'), $href);
            $figures['revenue_month'] = $this->money('Revenue this month', $revenue['month'], $account, $now->format('F Y'), $href);
        }

        $subscribers = $user->can(Permission::SubscribersView->value) ? $this->queries->subscriberCounts() : null;
        $subscriberHref = $this->link($user, 'subscribers.index', Permission::SubscribersView);

        if ($subscribers !== null) {
            $figures['active_subscribers'] = $this->count('Active subscribers', $subscribers['active'], 'With current access', $subscriberHref);
        }

        if ($user->can(Permission::SessionsView->value)) {
            $figures['online_subscribers'] = $this->count('Online subscribers', $this->queries->onlineSubscribers(), 'Connected now',
                $this->link($user, 'sessions.index', Permission::SessionsView));
        }

        if ($subscribers !== null) {
            $days = (int) config('reporting.dashboard.expiring_days', 7);
            $figures['expiring_subscribers'] = $this->count('Expiring soon', $subscribers['expiring'], "In the next {$days} days", $subscriberHref);
        }

        return $figures;
    }

    private function money(string $label, int $minor, Account $account, string $hint, ?string $href): array
    {
        return ['label' => $label, 'value' => $minor, 'formatted' => ReportingWorkspace::money($minor, $account)->format(), 'hint' => $hint, 'href' => $href];
    }

    private function count(string $label, int $value, string $hint, ?string $href): array
    {
        return ['label' => $label, 'value' => $value, 'formatted' => number_format($value), 'hint' => $hint, 'href' => $href];
    }

    private function link(User $user, string $route, Permission $permission): ?string
    {
        return Route::has($route) && $user->can($permission->value) ? route($route) : null;
    }
}
