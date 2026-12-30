# Audit stabilitas lokal

Baca `docs/stability-audit-checkpoint.md` sebelum menjalankan apa pun. Audit lima bulan sudah PASS; jangan mengulang pengujian yang selesai atau menimpa bukti.

Semua entry point pengujian memakai `bootstrap.php`, nama database tetap `Nora_ppc_perf_20261228`, storage/cache/log terisolasi, dan pemeriksaan `DB_NAME()` sebelum pekerjaan. `clone.php` adalah tahap provisioning yang sudah selesai; `isolation.php` hanya menggunakan SELECT tetap untuk pemeriksaan database aktif.

Artefak lokal tersimpan di `storage/performance/Nora_ppc_perf_20261228/` dan diabaikan Git. Jangan hapus fixture, hasil gagal awal, manifest, atau workbook hasil saat melanjutkan audit.

Untuk membaca ulang laporan tanpa menjalankan beban/database:

```powershell
php tests/performance/report.php
```

Jika ada perubahan baru yang memerlukan pengujian ulang tertentu, gunakan label baru dan hanya workload terdampak:

```powershell
powershell -NoProfile -File tests/performance/run.ps1 -Label nama_tahap_baru -Concurrency 1 -Repeats 1 -MemoryMiB 512 -Workloads workload_terdampak
```

Jangan menjalankan worker melalui artisan memakai konfigurasi database aktif. Runner menggunakan proses PHP tersembunyi, deadline terbatas, dan mematikan hanya worker yang dibuatnya sendiri. Pengujian concurrency impor melakukan rollback seluruh publikasi sementara; `post-concurrency.php` memeriksa dataset tetap utuh.

Hasil `reference_v2` memakai fixture final yang sama dengan hasil final, tanpa indeks tambahan dan dengan jalur eksekusi sebelum optimasi. Perbedaan urutan provenance Monthly diverifikasi terpisah oleh `compare-monthly.php`; tidak ada nilai atau urutan titik chart yang diabaikan.
