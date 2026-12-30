# Timestamp bisnis WIB

Penyimpanan timestamp bisnis baru menggunakan `Asia/Jakarta` (UTC+07:00), dengan tipe SQL Server `DATETIME` tetap dipertahankan. Nilai historis tidak dikonversi atau ditulis ulang.

## Hasil audit

- `config/app.php` menggunakan `Asia/Jakarta`.
- `AuditContext` menormalisasi timestamp eksplisit ke WIB. Untuk operasi normal, `writeTimestamp()` mengambil waktu saat penulisan sehingga job panjang tidak memakai waktu awal job untuk seluruh update.
- `AuditService::insertAttributes()` mengisi RegisterDate dan mengosongkan UpdateDate. `updateAttributes()` membuang seluruh override atribut registrasi dan mengisi UpdateDate/User/Pc terbaru.
- Seluruh 20 model bisnis memakai `HasBusinessColumns`. Hook `saving` mempertahankan nilai registrasi asli, mengabaikan pemalsuan timestamp, dan tidak mengubah timestamp pada save tanpa perubahan bisnis. Guard append-only tetap berlaku.
- Jalur bulk impor dan publikasi CV memakai AuditService. `CvMappingDeletions` tidak memiliki default RegisterDate; insert-nya tetap memakai AuditService. Tabel ini tidak diubah oleh migration.
- Update SQL langsung `VarianceResults` kini mengisi UpdateDate/User/Pc. Command backfill metadata mengisi audit update ketika nantinya dijalankan; command tersebut tidak dijalankan sebagai bagian perubahan ini.
- Trigger publikasi CV tetap mempertahankan registrasi dan menggunakan timestamp event pengikatan untuk UpdateDate snapshot.
- Filter tanggal Activity Log menggunakan batas hari WIB, tanpa mengubah batas itu ke UTC.
- Timestamp operasional impor, ekspor, dan variance (`StartedAt`, `CompletedAt`, `ExpiredAt`, `WarningsConfirmedAt`) serta pembanding kedaluwarsa menggunakan WIB. Metadata waktu unduhan JSON memakai ISO 8601 dengan offset +07:00.
- UTC eksplisit pada konversi tanggal kalender ke serial Excel di `ExcelReportGenerator` dan `MonthlyExcelReportGenerator` dipertahankan. Itu bukan penulisan timestamp database. Unix epoch untuk queue/TTL juga tidak membutuhkan konversi timezone.

## Migration

`2026_12_28_100000_use_wib_business_registration_defaults.php` mengganti GETUTCDATE() menjadi GETDATE() pada RegisterDate di:

Users, CarMakers, CarModels, Snapshots, ImportBatches, ImportValidations, SnapshotVersions, SnapshotWorksheets, SnapshotProducts, SnapshotPeriods, SnapshotOrderDetails, VarianceRuns, VarianceResults, VarianceDetails, ExportRequests, ActivityLogs, MasterCvs, CvMappings, CvVersions, SnapshotCvBindingChanges.

Migration memeriksa seluruh definisi sebelum DDL, mencari nama constraint melalui catalog SQL Server, dan mempertahankan nama constraint. Tidak ada UPDATE data, perubahan tipe, penambahan kolom, maupun perubahan indeks/trigger. `down()` mengembalikan default UTC tanpa mengubah data.

GETDATE() mengikuti timezone server. Migration menolak aktivasi jika offset server bukan +420 menit. Pemeriksaan server pada pengujian menunjukkan +420 menit.

Migration baru belum diterapkan secara permanen. Pengujiannya memakai transaksi rollback dan tidak mencatat migration sebagai sudah dijalankan. Saat penerapan, jalankan migration ini bersama versi aplikasi yang memakai WIB dan mulai ulang worker agar tidak ada worker lama yang menulis UTC. Selesaikan proses impor/ekspor aktif dari versi UTC sebelum peralihan: DATETIME lama tidak menyimpan offset, sehingga deadline lama tidak dapat dibedakan otomatis dari deadline WIB tanpa metadata tambahan. Data historis tetap memiliki angka waktu aslinya.

## Pengujian

```console
php tests/BusinessTimestampAudit.php
php tests/BusinessTimestampAudit.php --sqlsrv
```

Tes pertama memakai SQLite in-memory. Tes SQL Server menjalankan migration up/down dalam transaksi yang selalu di-rollback, dan insert/update hanya pada tabel sementara sesi. Cakupan: normalisasi UTC ke WIB, insert default SQL, insert aplikasi, update melewati tengah malam dengan konteks yang sama, registrasi immutable, save tanpa perubahan, bulk update, guard append-only, dan pelestarian nilai registrasi historis. Metadata tipe, nullability, ukuran kolom, serta nama constraint diperiksa sebelum/sesudah migration dan setelah rollback.
