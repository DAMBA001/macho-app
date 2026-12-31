<?php

namespace App\Services\Workspace;

use App\Enums\Permission;
use App\Models\User;
use App\Services\AlertService;
use App\Services\RolePermissionService;
use Illuminate\Support\Facades\Route;

/**
 * Builds the console sidebar from the signed-in user's permissions.
 */
class ConsoleNavigation
{
    public function __construct(
        private readonly RolePermissionService $permissions,
        private readonly AlertService $alerts,
    ) {}

    /**
     * @return list<array{label: ?string, items: list<array<string, mixed>>}>
     */
    public function groups(User $user): array
    {
        $monitoring = [];

        if ($this->permissions->canReadOperationalData($user)) {
            $unread = $user->account ? (int) $this->alerts->unreadCount($user->account) : 0;

            $monitoring = [
                $this->item('Sites', 'sites.index', 'sites'),
                $this->item('APs', 'access-points.index', 'wifi'),
                $this->item('Chains', 'chains.index', 'network'),
                $this->item('Scans', 'scans.index', 'scan'),
                $this->item('Faults', 'faults.index', 'fault'),
                $this->item('Activity', 'activity.index', 'activity'),
                $this->item('Alerts', 'alerts.index', 'bell', $unread),
                $this->item('Reports', 'reports.index', 'report'),
            ];
        }

        if ($this->permissions->canManageOperationalData($user)) {
            $monitoring[] = $this->item('Scanner Readiness', 'scanner-readiness.index', 'shield');
        }

        $modules = $this->modules($user);

        $groups = [
            ['label' => null, 'items' => [$this->item('Dashboard', 'dashboard', 'dashboard')]],
            ['label' => 'ISP', 'items' => array_values(array_filter($modules, fn (array $item) => $item['group'] === 'isp'))],
            ['label' => 'Monitoring', 'items' => $monitoring],
            ['label' => 'Workspace', 'items' => array_values(array_filter($modules, fn (array $item) => $item['group'] === 'workspace'))],
        ];

        return array_values(array_filter($groups, fn (array $group) => $group['items'] !== []));
    }

    /**
     * Modules this user may open, limited to routes that exist.
     *
     * @return list<array<string, mixed>>
     */
    public function modules(User $user): array
    {
        $entries = [
            ['Analytics', 'analytics.index', Permission::ReportsView, 'report', 'isp', 'Review revenue and subscriber trends.'],
            ['Subscribers', 'subscribers.index', Permission::SubscribersView, 'subscribers', 'isp', 'Find and manage customer connections.'],
            ['Packages', 'packages.index', Permission::PackagesView, 'packages', 'isp', 'Review the internet packages you sell.'],
            ['Routers', 'routers.index', Permission::RoutersView, 'router', 'isp', 'See your routers and their connection status.'],
            ['Sessions', 'sessions.index', Permission::SessionsView, 'network', 'isp', 'See who is online right now.'],
            ['Payments', 'payments.index', Permission::PaymentsView, 'billing', 'isp', 'Track and record customer payments.'],
            ['Invoices', 'invoices.index', Permission::InvoicesView, 'report', 'isp', 'Bill subscribers and follow up on invoices.'],
            ['Vouchers', 'vouchers.index', Permission::VouchersView, 'packages', 'isp', 'Generate and print access vouchers.'],
            ['Captive portal', 'hotspot.index', Permission::WorkspaceManage, 'wifi', 'isp', 'Set up the page hotspot customers use to buy access.'],
            ['Messages', 'messages.index', Permission::MessagesView, 'bell', 'isp', 'Review messages sent to subscribers.'],
            ['Tickets', 'tickets.index', Permission::TicketsView, 'fault', 'isp', 'Follow up on customer support requests.'],
            ['Leads', 'leads.index', Permission::LeadsView, 'team', 'isp', 'Track prospective customers.'],
            ['Expenses', 'expenses.index', Permission::ExpensesView, 'report', 'isp', 'Record and review business expenses.'],
            ['Equipment', 'equipment.index', Permission::EquipmentView, 'router', 'isp', 'Manage equipment stock and assignments.'],
            ['Exports', 'exports.index', Permission::ReportsView, 'report', 'isp', 'Download subscribers, payments and sessions as CSV.'],
            ['Getting started', 'getting-started.index', Permission::WorkspaceManage, 'activity', 'workspace', 'Follow the steps to your first paid subscriber.'],
            ['Team', 'team.index', Permission::StaffView, 'team', 'workspace', 'See the staff in this workspace.'],
            ['Workspace settings', 'workspace.settings', Permission::WorkspaceManage, 'settings', 'workspace', 'Manage branding, support contacts and regional settings.'],
            ['Customer portal', 'portal-settings.index', Permission::WorkspaceManage, 'settings', 'workspace', 'Set up the portal subscribers sign in to.'],
            ['Audit log', 'audit.index', Permission::AuditView, 'activity', 'workspace', 'See who changed what in this workspace.'],
            ['API and webhooks', 'developer.index', Permission::DeveloperManage, 'settings', 'workspace', 'Manage API tokens and webhooks.'],
            ['Billing', 'billing.index', Permission::PlatformBillingManage, 'billing', 'workspace', 'Manage your MACHO APP subscription.'],
        ];

        $items = [];

        foreach ($entries as [$label, $route, $permission, $icon, $group, $description]) {
            if (! Route::has($route) || ! $user->hasPermission($permission)) {
                continue;
            }

            if (in_array($route, ['workspace.settings', 'getting-started.index'], true) && $user->account_id === null) {
                continue;
            }

            $items[] = $this->item($label, $route, $icon) + ['group' => $group, 'description' => $description];
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private function item(string $label, string $route, string $icon, int $badge = 0): array
    {
        $prefix = str_contains($route, '.') ? strstr($route, '.', true).'.*' : $route;

        return [
            'label' => $label,
            'route' => $route,
            'url' => route($route),
            'icon' => $icon,
            'badge' => $badge,
            'active' => request()->routeIs($prefix),
        ];
    }
}
