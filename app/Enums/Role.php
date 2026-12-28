<?php

namespace App\Enums;

enum Role: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Finance = 'finance';
    case Support = 'support';
    case Sales = 'sales';
    case Technician = 'technician';
    case Viewer = 'viewer';

    /** @return list<Permission> */
    public function permissions(): array
    {
        return match ($this) {
            self::Owner => Permission::cases(),
            self::Admin => [
                Permission::WorkspaceManage,
                Permission::StaffView,
                Permission::StaffManage,
                Permission::AuditView,
                Permission::PackagesView,
                Permission::PackagesManage,
                Permission::SubscribersView,
                Permission::SubscribersCreate,
                Permission::SubscribersUpdate,
                Permission::SubscribersDelete,
                Permission::SubscribersChangeExpiry,
                Permission::SubscribersViewCredentials,
                Permission::SubscribersImport,
                Permission::SubscribersExport,
                Permission::RoutersView,
                Permission::RoutersManage,
                Permission::RoutersOperate,
                Permission::SessionsView,
                Permission::SessionsManage,
                Permission::PaymentsView,
                Permission::PaymentsCreate,
                Permission::PaymentsReverse,
                Permission::PaymentsExport,
                Permission::RevenueView,
                Permission::InvoicesView,
                Permission::InvoicesManage,
                Permission::VouchersView,
                Permission::VouchersManage,
                Permission::MessagesView,
                Permission::MessagesSend,
                Permission::TicketsView,
                Permission::TicketsManage,
                Permission::LeadsView,
                Permission::LeadsManage,
                Permission::ExpensesView,
                Permission::ExpensesManage,
                Permission::EquipmentView,
                Permission::EquipmentManage,
                Permission::ReportsView,
                Permission::IntegrationsManage,
                Permission::DeveloperManage,
            ],
            self::Finance => [
                Permission::PackagesView,
                Permission::SubscribersView,
                Permission::SubscribersUpdate,
                Permission::SubscribersExport,
                Permission::PaymentsView,
                Permission::PaymentsCreate,
                Permission::PaymentsReverse,
                Permission::PaymentsExport,
                Permission::RevenueView,
                Permission::InvoicesView,
                Permission::InvoicesManage,
                Permission::VouchersView,
                Permission::ExpensesView,
                Permission::ExpensesManage,
                Permission::EquipmentView,
                Permission::ReportsView,
                Permission::MessagesView,
                Permission::MessagesSend,
                Permission::AuditView,
            ],
            self::Support => [
                Permission::PackagesView,
                Permission::SubscribersView,
                Permission::SubscribersCreate,
                Permission::SubscribersUpdate,
                Permission::SubscribersViewCredentials,
                Permission::RoutersView,
                Permission::SessionsView,
                Permission::SessionsManage,
                Permission::PaymentsView,
                Permission::InvoicesView,
                Permission::VouchersView,
                Permission::MessagesView,
                Permission::MessagesSend,
                Permission::TicketsView,
                Permission::TicketsManage,
                Permission::LeadsView,
                Permission::LeadsManage,
                Permission::EquipmentView,
            ],
            self::Sales => [
                Permission::PackagesView,
                Permission::SubscribersView,
                Permission::SubscribersCreate,
                Permission::LeadsView,
                Permission::LeadsManage,
                Permission::MessagesView,
                Permission::MessagesSend,
                Permission::VouchersView,
            ],
            self::Technician => [
                Permission::PackagesView,
                Permission::SubscribersView,
                Permission::RoutersView,
                Permission::RoutersOperate,
                Permission::SessionsView,
                Permission::SessionsManage,
                Permission::TicketsView,
                Permission::TicketsManage,
                Permission::EquipmentView,
                Permission::EquipmentManage,
            ],
            self::Viewer => [
                Permission::PackagesView,
                Permission::SubscribersView,
                Permission::RoutersView,
                Permission::SessionsView,
                Permission::TicketsView,
                Permission::EquipmentView,
            ],
        };
    }

    public function allows(Permission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }
}
