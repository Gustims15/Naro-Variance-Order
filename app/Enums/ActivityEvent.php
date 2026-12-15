<?php

namespace App\Enums;

enum ActivityEvent: string
{
    case Login = 'authentication.login';
    case LoginFailed = 'authentication.login_failed';
    case Logout = 'authentication.logout';
    case ActionFailed = 'operations.action_failed';
    case UserCreated = 'users.create';
    case UserEdited = 'users.edit';
    case UserRoleChanged = 'users.role';
    case UserStatusChanged = 'users.status';
    case UserPasswordChanged = 'users.password';
    case CustomerCreated = 'customers.create';
    case CustomerEdited = 'customers.edit';
    case CustomerStatusChanged = 'customers.status';
    case CustomerDeleted = 'customers.delete';
    case CvCreated = 'master_cv.create';
    case CvEdited = 'master_cv.edit';
    case CvDeactivated = 'master_cv.deactivate';
    case CvReactivated = 'master_cv.reactivate';
    case CvDeleted = 'master_cv.delete';
    case CvImported = 'master_cv.import';
    case CvImportFailed = 'master_cv.import_failed';
    case OrderImported = 'order_import.import';
    case OrderValidated = 'order_import.validate';
    case OrderQueued = 'order_import.queue';
    case OrderImportFailed = 'order_import.import_failed';
    case OrderImportCancelled = 'order_import.cancel';
    case OrderImportDeleted = 'order_import.delete';
    case CarModelsRegistered = 'car_models.register';
    case VarianceCalculated = 'variance.calculate';
    case VarianceQueued = 'variance.queue';
    case VarianceFailed = 'variance.calculate_failed';
    case ExportQueued = 'exports.queue';
    case ExportCompleted = 'exports.complete';
    case ExportFailed = 'exports.generate_failed';
    case ExportDownloaded = 'exports.download';
    case ExportDownloadClaimed = 'exports.download_claim';
    case ExportDownloadFailed = 'exports.download_failed';
    case ExportExpired = 'exports.expire';

    public function module(): string
    {
        return explode('.', $this->value, 2)[0];
    }

    public function failed(): bool
    {
        return str_ends_with($this->value, '_failed');
    }

    public function label(): string
    {
        return match ($this) {
            self::Login => 'Login berhasil',
            self::LoginFailed => 'Login gagal',
            self::Logout => 'Logout',
            self::ActionFailed => 'Tindakan gagal',
            self::UserCreated => 'Tambah pengguna',
            self::UserEdited => 'Edit pengguna',
            self::UserRoleChanged => 'Ubah role pengguna',
            self::UserStatusChanged => 'Ubah status akun',
            self::UserPasswordChanged => 'Ubah password',
            self::CustomerCreated => 'Tambah customer',
            self::CustomerEdited => 'Edit customer',
            self::CustomerStatusChanged => 'Ubah status customer',
            self::CustomerDeleted => 'Hapus customer',
            self::CvCreated => 'Tambah Master CV',
            self::CvEdited => 'Edit Master CV',
            self::CvDeactivated => 'Nonaktifkan Master CV',
            self::CvReactivated => 'Aktifkan kembali Master CV',
            self::CvDeleted => 'Hapus Master CV',
            self::CvImported => 'Impor Excel berhasil',
            self::CvImportFailed => 'Impor Excel gagal',
            self::OrderImported => 'Impor order berhasil',
            self::OrderValidated => 'Validasi file order berhasil',
            self::OrderQueued => 'Masukkan impor order ke antrean',
            self::OrderImportFailed => 'Impor order gagal',
            self::OrderImportCancelled => 'Batalkan impor order',
            self::OrderImportDeleted => 'Hapus data impor order',
            self::CarModelsRegistered => 'Daftarkan model kendaraan',
            self::VarianceCalculated => 'Hitung variance snapshot',
            self::VarianceQueued => 'Jadwalkan variance snapshot',
            self::VarianceFailed => 'Perhitungan variance gagal',
            self::ExportQueued => 'Jadwalkan export Excel',
            self::ExportCompleted => 'Export Excel selesai',
            self::ExportFailed => 'Export Excel gagal',
            self::ExportDownloaded => 'Download laporan export',
            self::ExportDownloadClaimed => 'Mulai download export',
            self::ExportDownloadFailed => 'Respons download tidak selesai',
            self::ExportExpired => 'Laporan export kedaluwarsa',
        };
    }

    /** @return list<string> */
    public function fields(): array
    {
        return match ($this) {
            self::UserCreated => ['User', 'FullName', 'Role', 'IsActive'],
            self::UserEdited => ['User', 'FullName', 'NikChanged'],
            self::UserRoleChanged => ['Role'],
            self::UserStatusChanged, self::CustomerStatusChanged => ['IsActive'],
            self::CustomerCreated => ['CustomerName', 'IsActive'],
            self::CustomerEdited => ['CustomerName'],
            self::CustomerDeleted => ['CustomerName', 'IsActive', 'IsDeleted'],
            self::CvCreated, self::CvEdited, self::CvDeactivated, self::CvReactivated, self::CvDeleted => ['ProductNo', 'CvCode', 'IsActive'],
            self::CvImported => ['Input', 'New', 'Changed', 'Unchanged', 'Deactivated', 'Duplicates'],
            self::OrderImported, self::OrderValidated => ['Worksheets', 'Products', 'Periods', 'Details', 'Duplicate'],
            self::OrderImportFailed => ['Errors'],
            self::OrderImportCancelled, self::OrderImportDeleted => ['ImportBatchId', 'SnapshotVersionId', 'Status', 'IsDeleted', 'Result'],
            self::ActionFailed => ['Subject'],
            self::CarModelsRegistered => ['RegisteredModels'],
            self::VarianceQueued => ['PreviousVersionId', 'LatestVersionId', 'AlgorithmVersion'],
            self::ExportQueued, self::ExportCompleted, self::ExportFailed, self::ExportDownloaded,
            self::ExportDownloadClaimed, self::ExportDownloadFailed, self::ExportExpired => ['BatchId', 'ReportType', 'Status'],
            default => [],
        };
    }

    public static function modules(): array
    {
        return [
            'authentication' => 'Autentikasi',
            'users' => 'Kelola Pengguna',
            'customers' => 'Master Customer',
            'master_cv' => 'Master CV',
            'order_import' => 'Impor Data Order',
            'operations' => 'Tindakan Pengguna',
            'car_models' => 'Model Kendaraan',
            'variance' => 'Variance',
            'exports' => 'Export Laporan',
        ];
    }
}
