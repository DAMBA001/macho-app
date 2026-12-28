<?php

namespace App\Enums;

enum Permission: string
{
    case WorkspaceManage = 'workspace.manage';
    case StaffView = 'staff.view';
    case StaffManage = 'staff.manage';
    case AuditView = 'audit.view';
    case PlatformBillingManage = 'platform_billing.manage';
    case PackagesView = 'packages.view';
    case PackagesManage = 'packages.manage';
    case SubscribersView = 'subscribers.view';
    case SubscribersCreate = 'subscribers.create';
    case SubscribersUpdate = 'subscribers.update';
    case SubscribersDelete = 'subscribers.delete';
    case SubscribersChangeExpiry = 'subscribers.change_expiry';
    case SubscribersViewCredentials = 'subscribers.view_credentials';
    case SubscribersImport = 'subscribers.import';
    case SubscribersExport = 'subscribers.export';
    case RoutersView = 'routers.view';
    case RoutersManage = 'routers.manage';
    case RoutersOperate = 'routers.operate';
    case SessionsView = 'sessions.view';
    case SessionsManage = 'sessions.manage';
    case PaymentsView = 'payments.view';
    case PaymentsCreate = 'payments.create';
    case PaymentsReverse = 'payments.reverse';
    case PaymentsExport = 'payments.export';
    case RevenueView = 'revenue.view';
    case InvoicesView = 'invoices.view';
    case InvoicesManage = 'invoices.manage';
    case VouchersView = 'vouchers.view';
    case VouchersManage = 'vouchers.manage';
    case MessagesView = 'messages.view';
    case MessagesSend = 'messages.send';
    case TicketsView = 'tickets.view';
    case TicketsManage = 'tickets.manage';
    case LeadsView = 'leads.view';
    case LeadsManage = 'leads.manage';
    case ExpensesView = 'expenses.view';
    case ExpensesManage = 'expenses.manage';
    case EquipmentView = 'equipment.view';
    case EquipmentManage = 'equipment.manage';
    case ReportsView = 'reports.view';
    case IntegrationsManage = 'integrations.manage';
    case DeveloperManage = 'developer.manage';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
