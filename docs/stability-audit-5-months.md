# Audit stabilitas NORA-PPC — 5 bulan

Status akhir: **PASS** untuk cakupan pengujian di bawah.

Database pengujian: `Nora_ppc_perf_20261228`. Database aktif `Nora_ppc` tidak menerima migration, fixture, atau transaksi pengujian. Verifikasi inventaris tabel, nama impor sintetis, dan indeks tambahan tersimpan di `isolation.json`.

Dataset final: 9 workbook asli November–Desember 2026 dan 12 workbook sintetis Januari–Maret 2027; 21 snapshot aktif, 42 worksheet, 29.660 kemunculan produk, 771.160 detail order. Masing-masing worksheet/snapshot mempertahankan struktur dan pola sumber. Qty/Cum sintetis dikalikan 1,05 / 0,95 / 1,10; SR Issue Date dan ETD digeser 28 / 56 / 91 hari.

Fixture awal memiliki header bulan shared-string yang belum bergeser. Kesalahan fixture diperbaiki melalui revisi impor resmi di database pengujian; data historis tetap ada. Hasil Monthly sebelum perbaikan tidak digunakan sebagai bukti akhir. Baseline `reference_v2` dan hasil akhir menggunakan snapshot final yang sama.

Monthly Summary memakai filter November–Maret, tetapi kolom yang memenuhi aturan bisnis adalah Desember–Maret. Anchor tanggal pada lima workbook asli November menunjuk bulan chart Desember. Data sumber dan aturan ini tidak diubah; bukti per worksheet ada di `coverage.json`.

## Sebelum dan sesudah optimasi

Baseline final memakai indeks sebelum migration, strategi join sebelumnya, serta indeks cell cache Monthly sebelumnya. Kedua sisi memakai PHP 512 MiB dan OPcache CLI aktif. Nilai di bawah merupakan satu pengukuran per workload, bukan SLA.

| Workload | Sebelum (detik) | Sesudah (detik) | PHP sebelum/sesudah (MiB) | SQL CPU sebelum/sesudah (ms) | Regresi hasil |
|---|---:|---:|---:|---:|---|
| dashboard_weekly | 9.006 | 3.796 | 16 / 16 | 8411 / 4082 | PASS |
| dashboard_monthly | 122.387 | 17.693 | 40 / 38 | 110313 / 12670 | PASS |
| summary_data | 6.557 | 2.474 | 6 / 4 | 5063 / 1656 | PASS |
| monthly_data | 3.929 | 3.990 | 206 / 206 | 907 / 657 | PASS |
| export_monthly | 34.220 | 43.386 | 428 / 364 | 1063 / 484 | PASS |

Regresi membandingkan hash hasil JSON dan seluruh bagian XLSX selain metadata `docProps`. Pada dashboard Monthly, perbedaan hash ditelusuri hingga dua record provenance yang bertukar urutan akibat GROUP BY tanpa ORDER BY. Pemeriksaan tambahan menormalkan hanya urutan `order_variance[*].comparison_sources`: seluruh nilai, tipe, label, dan urutan titik chart tetap sama secara ketat. Respons diagnosis juga harus cocok dengan fingerprint baseline/final yang sudah tersimpan. Tidak ada perubahan logika aplikasi untuk penyesuaian audit ini. Perbandingan XML Monthly memverifikasi nilai, formula, styles, merge, dan struktur worksheet tetap identik.

## Pengujian final

| Workload | Durasi proses (detik) | PHP peak (MiB) | OS working set peak (MiB) | PHP CPU (detik) | SQL CPU (ms) | Status |
|---|---:|---:|---:|---:|---:|---|
| dashboard_weekly | 3.796 | 16 | 67.8 | 0.453 | 4082 | PASS |
| dashboard_monthly | 17.693 | 38 | 91.1 | 2.172 | 12670 | PASS |
| dashboard_endpoint | 2.290 | 14 | 68.1 | 0.266 | 1139 | PASS |
| import_preview | 2.737 | 82 | 304.3 | 2.094 | 0 | PASS |
| monthly_data | 3.990 | 206 | 272.1 | 3.000 | 657 | PASS |
| summary_data | 2.474 | 4 | 57.0 | 0.125 | 1656 | PASS |
| export_NEW_PRODUCT | 2.541 | 30 | 65.0 | 0.297 | 1671 | PASS |
| export_NEW_ORDER | 2.741 | 36 | 71.9 | 0.594 | 2218 | PASS |
| export_monthly | 43.386 | 364 | 373.4 | 41.578 | 484 | PASS |
| export_summary | 2.502 | 24 | 62.0 | 0.219 | 1766 | PASS |
| export_ORDER | 131.103 | 416 | 427.5 | 119.062 | 16646 | PASS |
| export_ORDER_VARIANCE | 153.908 | 438 | 454.8 | 138.844 | 16686 | PASS |

| Skenario | Concurrency | Operasi | Wall time (detik) | Peak PHP gabungan OS (MiB) | Peak SQL OS (MiB) | Timeout |
|---|---:|---:|---:|---:|---:|---:|
| final_v2 | 1 | 10 | 89.646 | 373.4 | 1348.6 | 0 |
| exports_v2 | 2 | 2 | 154.682 | 738.7 | 2214.9 | 0 |
| mixed_v3 | 4 | 8 | 41.703 | 544.6 | 1043.3 | 0 |
| stress_v2 | 8 | 24 | 26.240 | 539.5 | 2151.6 | 0 |

Skenario campuran menjalankan dashboard Weekly, dashboard Monthly, impor lengkap sampai kalkulasi variance, dan export Summary. Impor di skenario campuran dibungkus rollback agar dataset pembanding tetap sama. Stress menjalankan 24 permintaan Weekly tanpa cache dengan maksimal 8 proses aktif. Dua export Weekly besar dijalankan bersamaan.

Dua kegagalan impor `mixed_v2` disebabkan batas tunggu exclusive lock 5 detik. Sesudah batas tunggu menjadi 30 detik, `mixed_v3` lulus 8/8 operasi; job commit impor masing-masing 7,473 dan 7,897 detik, di bawah deadline 55 detik. Bukti gagal lama tetap disimpan. Pengujian yang sebelumnya sudah PASS tidak dijalankan ulang pada tahap lanjutan.

SQL logical reads dan jumlah event query Laravel per workload tersedia pada JSON hasil; contoh before/after logical reads:

| Workload | Logical reads sebelum | Logical reads sesudah |
|---|---:|---:|
| dashboard_weekly | 3770744 | 1220003 |
| dashboard_monthly | 7703396 | 5115318 |
| summary_data | 97283 | 1545662 |
| monthly_data | 589752 | 60377 |
| export_monthly | 589293 | 55932 |

## Pemeriksaan tambahan

- integrity: **PASS**.
- coverage: **PASS**.
- locks: **PASS**.
- isolation: **PASS**.
- Integritas: jumlah produk/detail dan total Qty/Cum setiap workbook, seluruh metadata SR/ETD/bulan/minggu, serta 799.542 detail variance diperiksa.
- Kapasitas: batas jumlah worksheet, luas worksheet, batas baris Excel, dan batas kolom Excel ditolak dengan validasi yang diharapkan.
- Workflow: submit idempoten, redelivery job idempoten, publikasi file, serta jumlah byte dan SHA-256 download diuji pada jalur Weekly dan Monthly Summary.
- Lock: dua shared reader dapat berjalan bersamaan; writer tetap eksklusif terhadap reader maupun writer lain.

## Perubahan dan batas operasional

- Migration baru menambah dua indeks baca laporan; hanya diterapkan pada database pengujian. Penerapan ke database aktif belum dilakukan.
- Forecast vs Actual menggunakan hash join untuk mencegah nested-loop spool berulang. Predikat dan agregasi tidak berubah.
- Pembaca dashboard/variance/summary memakai shared lock; penulis tetap memakai exclusive lock. Keduanya menunggu maksimal 30 detik, dengan deadline job impor tetap 55 detik.
- Monthly menggunakan compact cell-offset cache. Batas worker export dinaikkan dari 384 menjadi 512 MiB; deadline pengujian tetap 300 detik. Baseline awal kedua export Weekly gagal alokasi memori pada 384 MiB; setelah perubahan keduanya berhasil.
- Batas yang terbukti pada mesin ini: 8 pembaca bersamaan, 4 operasi campuran, dan 2 export Weekly besar bersamaan. Kapasitas di atas itu tidak diklaim. Tidak ada dependensi tambahan atau perubahan desain.

Pengukuran dilakukan pada service/controller dan job aplikasi melalui CLI, bukan load HTTP lewat browser/proxy. Database terisolasi memakai instance SQL dan host yang sama dengan aplikasi aktif; ini bukan simulasi mesin produksi terdedikasi. SQL CPU berasal dari sesi SQL masing-masing; working set SQL merupakan total proses instance. Nilai CPU proses SQL dari PowerShell tidak andal dan tidak digunakan. Query count/time dari Laravel tidak mencakup batch PDO langsung milik provider Weekly; CPU dan logical reads sesi tetap mencakupnya. RAM PHP berbeda dari working set OS, khususnya parsing XML. Tidak ada jaminan bebas timeout untuk beban di luar skenario yang diukur.

Bukti rinci lokal: `storage/performance/Nora_ppc_perf_20261228/results/final-summary.json`, JSON per workload, manifest fixture, workbook hasil, dan log diagnostik. Artefak data lokal dikecualikan dari Git.

Inventaris database aktif berubah karena aktivitas impor aplikasi lain sejak salinan awal; laporan ini tidak mengklaim jumlah baris aktif secara global tetap sama. Pemeriksaan isolasi menemukan nol impor sintetis, nol batch export audit, dan nol indeks audit di database aktif. Seluruh operasi audit yang menulis data memeriksa nama database pengujian sebelum berjalan.
