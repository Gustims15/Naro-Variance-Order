# Checkpoint pemulihan Family + CV — Monthly Summary

Tanggal: 29 Desember 2026. Status akhir: **PASS** untuk cakupan terfokus di bawah.

Implementasi mengacu pada commit `2e52c6d`, tanpa revert. Source lokal terbaru menjadi dasar; perubahan lain yang sudah ada di working tree dipertahankan. Tidak ada migration atau perubahan database aktif `Nora_ppc` dalam pekerjaan ini.

## Implementasi selesai

- Modal Monthly Summary menyediakan Family (default) dan Family + CV. Filter CV opsional hanya aktif pada Family + CV. Mengganti mode membersihkan pilihan CV lama. Lookup/cache mencakup grouping, CarMaker, CarLane, Family, dan rentang bulan.
- Controller, validator, manifest, otorisasi ulang request tersimpan, job, agregator, dan generator XLSX memakai mode yang sama. Family + CV selalu membutuhkan `ExportByCv`, termasuk ketika tidak memilih CV tertentu. Opsi UI juga mengikuti izin tersebut.
- Manifest Family + CV menyimpan `CvVersionId` untuk setiap snapshot, termasuk `null`. Job meneruskan binding lengkap; agregator menolak binding hilang atau berubah setelah submit. Timeline tetap mencakup seluruh snapshot relevan, termasuk saat suatu kelompok CV tidak muncul pada snapshot terbaru.
- Shared CV lock melindungi pembacaan mapping. Karena proses rebind juga memakai shared CV lock, baris snapshot ditahan dengan `sharedLock()` selama validasi/pembacaan. Dua reader dapat berjalan bersama, sementara writer binding tertahan. Pembaca Summary menggunakan shared variance lock.
- `MonthlySummaryCv` meringkas mapping menjadi satu baris per pasangan versi CV/Product No sebelum join Qty. CV ganda dan tanpa CV tetap menjadi kelompok terpisah; filter CV tertentu hanya menerima mapping tidak ambigu. Duplikat baris produk asli tetap dihitung sesuai aturan Summary, tanpa penggandaan akibat join mapping.
- Query Family tetap memakai jalur tanpa join CV. Struktur agregasi expected coverage + actual Qty + UNION ALL dipertahankan. Seleksi Family pada jalur CV menggunakan OPENJSON untuk menghindari pengulangan ribuan parameter SQL Server.
- Generator menambahkan kolom CV hanya dalam mode Family + CV, termasuk label `N/A (tanpa CV)` dan `N/A (CV ganda)`. Hasil Family sebelum/sesudah identik pada fixture: JSON sama persis dan seluruh bagian XLSX selain `docProps` memiliki hash yang sama.
- Aturan Diff terbaru tetap memakai dua SR terakhir yang siklusnya mencakup bulan terkait; Qty kosong tidak dilewati atau diganti nol. Layout terbaru, batas 500.000 sel, batas baris/kolom Excel, guard memori merge, dan penggabungan workbook multi-CarMaker dipertahankan.
- Konfigurasi 512 MiB, variance lock 30 detik, compact cell cache, dan hash join dashboard tidak diubah oleh pemulihan ini.

## Pengujian dan hasil

Database SQL Server terisolasi: **`Nora_ppc_perf_20261228`**. Runner menetapkan koneksi sebelum query pertama, memverifikasi `DB_NAME()`, dan menggunakan storage/log/view terpisah di `storage/performance/monthly-summary-cv`.

| Pemeriksaan | Hasil |
|---|---|
| Family default versus Family eksplisit; baseline JSON dan XLSX sebelum perubahan | PASS |
| Total Qty dan coverage; duplikat produk, nol, detail hilang, CV kosong/ganda | PASS |
| Filter CV opsional dan mapping historis per snapshot | PASS |
| Lookup mengikuti Family/rentang; Family menolak filter CV | PASS |
| 1.000 pilihan Family tanpa melewati batas parameter SQL Server | PASS |
| Izin ExportByCv, termasuk tanpa pilihan CV dan reotorisasi request tersimpan | PASS |
| Kolom/label CV di Excel serta guard kapasitas | PASS |
| Controller → manifest → job → XLSX multi-CarMaker | PASS |
| Filter CV melewati CarMaker tanpa kecocokan, tanpa memotong timeline snapshot | PASS |
| Binding hilang/stale ditolak; rebind membatalkan request CV lama | PASS |
| Dua shared reader bersamaan; writer binding tertahan | PASS |
| Render Blade: Family default, opsi Family + CV mengikuti izin | PASS |
| 9 pengujian JavaScript terfokus untuk policy/payload/lookup | PASS |
| PHP syntax pada 9 file terkait dan diff whitespace file yang disentuh | PASS |
| Build frontend `npm.cmd run build` | PASS |

Tidak ada FAIL terbuka. Skenario integrasi memakai fixture kecil dan rollback, bukan pengulangan audit stabilitas lima bulan. Peak PHP run fitur yang selesai tercatat 62 MiB; test lock 24 MiB; render modal 26 MiB. Ini bukan klaim kapasitas maksimal mode CV atau hasil load test browser.

Untuk fault injection CV ganda, runner menambahkan satu mapping historis tertutup yang overlap hanya dalam transaksi pada database terisolasi. Trigger range dinonaktifkan sementara dan langsung diaktifkan kembali. Seluruh fixture di-rollback; inventaris baris sebelum/sesudah sama dan trigger diverifikasi aktif. Tidak ada trigger/constraint database aktif yang disentuh.

## Bukti dan kelanjutan

- `storage/performance/monthly-summary-cv/results/focused-20261229-160630.json`: sembilan skenario fitur PASS, rollback PASS, peak 62 MiB.
- Run lanjutan sebelum interupsi mencetak sepuluh skenario fitur PASS, termasuk 1.000 Family dan seluruh skenario sebelumnya sesudah penyesuaian OPENJSON. Run tersebut tertahan di test lock sebelum JSON akhir ditulis; bukti skenario 1.000 Family berasal dari output terminal sesi itu.
- `storage/performance/monthly-summary-cv/results/focused-20261229-195045.json`: test lock yang dilanjutkan secara terpisah PASS; rollback PASS.
- `storage/performance/monthly-summary-cv/results/focused-20261229-195216.json`: render modal/izin PASS.
- `storage/performance/monthly-summary-cv/reference/`: salinan tiga class Family sebelum perubahan untuk perbandingan lokal, bukan source aplikasi yang dijalankan produksi.
- `storage/performance/monthly-summary-cv/results/restoration-checkpoint.json`: ringkasan bukti dan hash source saat penutupan.
- Build yang dihasilkan: `public/build/assets/app-DHdWTnr0.js`; CSS `app-gZeB1XY0.css`.

Kegagalan awal helper test (array union tidak menimpa daftar snapshot kosong) sudah diperbaiki dan sembilan skenario lulus. Test lock sempat menunggu karena SET LOCK_TIMEOUT terpisah tidak bertahan pada prepared batch SQLSRV. Runner kini menyatukan SET dan SELECT serta memberi query timeout cadangan 5 detik. Saat melanjutkan, tidak ada proses test lama tersisa. Test lock kemudian lulus tanpa menjalankan ulang skenario fitur.

Runner: `tests/MonthlySummaryCvIntegration.php`. Opsi `--locks-only` dan `--view-only` memungkinkan pemeriksaan terpisah. Jangan mengulang kasus PASS tanpa perubahan relevan. Untuk regresi baru, jalankan hanya pemeriksaan yang terdampak; jangan menjalankan suite `tests/performance` lima bulan atau migration ke database aktif.

File implementasi utama: `MonthlySummaryCv`, `MonthlyReportFilter`, `MonthlySummaryDataProvider`, `MonthlySummaryRows`, `MonthlySummaryExcelReportGenerator`, `ExportController`, `ExportManifest`, `GenerateExportBatch`, modal export, `dashboard-export.js`, serta helper policy/cache opsi. Tidak ada pekerjaan implementasi atau verifikasi terfokus yang tertunda pada checkpoint ini.
