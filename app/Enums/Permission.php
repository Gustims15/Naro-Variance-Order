<?php

namespace App\Enums;

enum Permission: string
{
    case ViewDashboard = 'view-dashboard';
    case ImportOrders = 'import-orders';
    case ViewImportHistory = 'view-import-history';
    case ReviseSnapshot = 'revise-snapshot';
    case RestoreSnapshot = 'restore-snapshot';
    case ProcessVariance = 'process-variance';
    case SelectExportFilters = 'select-export-filters';
    case ExportAll = 'export-all';
    case ExportSelected = 'export-selected';
    case ExportBulk = 'export-bulk';
    case ExportByCv = 'export-by-cv';
    case ManageCustomers = 'manage-customers';
    case DeleteCustomers = 'delete-customers';
    case ViewMasterCv = 'view-master-cv';
    case ManageMasterCv = 'manage-master-cv';
    case ImportCv = 'import-cv';
    case RebindSnapshotCv = 'rebind-snapshot-cv';
    case ManageUsers = 'manage-users';
    case ChangeUserRoles = 'change-user-roles';
    case ViewActivityLogs = 'view-activity-logs';

    public function allows(UserRole $role): bool
    {
        return in_array($role, match ($this) {
            self::ViewDashboard, self::ImportOrders, self::ViewImportHistory, self::ReviseSnapshot,
            self::SelectExportFilters, self::ExportAll, self::ExportSelected, self::ExportBulk,
            self::ExportByCv, self::ViewMasterCv => [UserRole::SuperAdmin, UserRole::Admin, UserRole::Staff],
            self::RestoreSnapshot, self::ManageCustomers, self::ManageMasterCv, self::ImportCv,
            self::ManageUsers, self::ViewActivityLogs => [UserRole::SuperAdmin, UserRole::Admin],
            self::ProcessVariance, self::ChangeUserRoles, self::RebindSnapshotCv, self::DeleteCustomers => [UserRole::SuperAdmin],
        }, true);
    }
}
