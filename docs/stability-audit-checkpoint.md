# Checkpoint audit NORA-PPC lima bulan

## Tahap 1 — pemeriksaan bukti tersimpan (29 Desember 2026)

Database pengujian: `Nora_ppc_perf_20261228`. Jangan seed ulang atau menjalankan migration pada `Nora_ppc` aktif.

- PASS: dataset final, integritas, kapasitas, lock shared/exclusive, workflow export/download, isolasi artefak pengujian.
- PASS: seluruh export final; dua export Weekly besar bersamaan selesai dalam 131–154 detik tanpa timeout.
- PASS: stress 24 permintaan Weekly pada concurrency 8. Tidak perlu diulang.
- Belum PASS: kesetaraan hasil dashboard Monthly sebelum/sesudah indeks.
- FAIL: dua impor pada `mixed_v2`, menunggu lock exclusive sampai batas 5 detik.

Bukti rinci berada di `storage/performance/Nora_ppc_perf_20261228/results`. Hasil gagal lama harus tetap disimpan; pengujian tindak lanjut memakai label baru. Tahap berikutnya: diagnosis selisih respons Monthly, kemudian perbaikan dan pengujian ulang skenario impor bersamaan yang gagal.

## Tahap 2 — diagnosis regresi Monthly

- Respons baseline berhasil direproduksi dengan fingerprint yang sama; indeks pengujian dipulihkan sesudah diagnosis.
- Selisih hanya pertukaran urutan dua record `order_variance[2].comparison_sources` pada Desember. Kedua record lengkap identik sebagai kumpulan sumber; Qty, Cum, variance, header, urutan titik chart, dan semua field lain tidak berubah.
- Perbandingan semantik hanya menormalkan urutan record provenance tersebut. Tidak mengabaikan field, nilai, tipe, atau urutan array chart. Bukti: `monthly-differences.json` dan `monthly-regression.json`.
- Tidak ada perubahan logika/dashboard untuk menangani selisih ini.

## Tahap 3 — perbaikan contention impor

- `VarianceLock` kini menunggu maksimal 30 detik untuk shared maupun exclusive lock. Penulis tetap exclusive; deadline job impor tetap 55 detik.
- Skenario gagal diuji ulang sebagai `mixed_v3`, concurrency 4, dua putaran: 8/8 operasi PASS, tanpa timeout. Dua impor selesai sekitar 15 detik.
- Pengujian export besar dan stress Weekly yang sudah PASS tidak diulang.
- Berikutnya: gabungkan bukti akhir, periksa hasil transaksi rollback tetap utuh, dan validasi laporan akhir.

## Tahap 4 — penutupan bukti

- **PASS: 44/44 operasi final**, tanpa timeout: 10 operasi individual, 2 export Weekly bersamaan, 8 operasi campuran, dan 24 permintaan stress Weekly.
- `post-concurrency.json`: 21 version ID pembanding tetap sama, 771.160 detail tetap utuh, seluruh variance current COMPLETED, snapshot sementara impor tidak tersisa, dan dua indeks pengujian sudah dipulihkan.
- `monthly-regression.json`: baseline, hasil final, dan dua respons concurrency identik setelah hanya urutan provenance dinormalkan. Semua nilai dan urutan chart dibandingkan ketat.
- `final-summary.json`: status PASS, daftar kegagalan terbuka kosong. `mixed_v2` tetap disimpan sebagai bukti kegagalan sebelum perbaikan.
- Laporan akhir: [stability-audit-5-months.md](stability-audit-5-months.md).
- Tidak ada pekerjaan audit terbuka dalam cakupan CLI service/controller/job yang diuji. Pengujian HTTP/proxy/browser dan kapasitas di atas concurrency yang dicatat tidak diklaim.
- Migration indeks belum diterapkan ke database aktif, sesuai batasan pengguna. Aktivitas impor lain di database aktif dicatat terpisah; tidak ditemukan artefak audit di sana.

Untuk melanjutkan kelak, baca checkpoint ini dan `final-summary.json` terlebih dahulu. Jangan jalankan ulang `clone.php`, `seed.php`, `prepare.php`, atau full suite. Runner menolak label yang sudah memiliki bukti agar hasil sebelumnya tidak tertimpa.
