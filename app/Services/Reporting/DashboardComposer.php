<?php

namespace App\Services\Reporting;

use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class DashboardComposer
{
    public function __construct(
        private readonly DashboardFigures $figures,
        private readonly TenantContext $tenant,
    ) {}

    public function compose(View $view): void
    {
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || ! DashboardFigures::visibleTo($user) || $user->account === null) {
            $view->with('reportingDashboard', null);

            return;
        }

        $figures = $this->tenant->runAs((int) $user->account_id, fn () => $this->figures->for($user));

        $view->with('reportingDashboard', $figures === [] ? null : [
            'figures' => $figures,
            'pollSeconds' => (int) config('reporting.dashboard.poll_seconds', 30),
            'timezone' => ReportingWorkspace::timezone($user->account),
        ]);
    }
}
