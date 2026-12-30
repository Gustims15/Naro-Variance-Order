<?php
$root=dirname(__DIR__,2);
$results=$root.'/storage/performance/Nora_ppc_perf_20261228/results';
$read=static function(string $name)use($results):array{
    $path=$results.'/'.$name.'.json';
    if(!is_file($path))throw new RuntimeException('Missing evidence: '.$name);
    return json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
};
$failures=[];$batches=[];$records=[];$comparisons=[];
foreach(['final_v2'=>10,'exports_v2'=>2,'mixed_v3'=>8,'stress_v2'=>24] as $label=>$expected){
    $batch=$read($label.'-processes');
    if(count($batch['records'])!==$expected)$failures[]=$label.' incomplete';
    foreach($batch['records'] as $process){
        $key=$label.'-'.$process['workload'].'-'.$process['iteration'];
        if($process['exit_code']!==0||$process['timeout']){$failures[]=$key.' process failed';continue;}
        $row=$read($key);
        if($row['status']!=='PASS')$failures[]=$key.' failed';
        $records[$key]=$row+['process'=>$process];
    }
    $batches[$label]=$batch;
}
foreach(['dashboard_weekly','dashboard_monthly','summary_data','monthly_data','export_monthly'] as $workload){
    $before=$read('reference_v2-'.$workload.'-1');$after=$read('final_v2-'.$workload.'-1');
    $same=$before['status']==='PASS'&&$after['status']==='PASS'&&$before['fingerprint']===$after['fingerprint'];
    if($workload==='dashboard_monthly'&&!$same){
        $proof=$read('monthly-regression');
        $same=$proof['status']==='PASS'&&$proof['baseline_fingerprint']===$before['fingerprint']&&$proof['final_fingerprint']===$after['fingerprint'];
    }
    if(!$same)$failures[]=$workload.' reference regression mismatch';
    $comparisons[$workload]=['status'=>$same?'PASS':'FAIL','before_ms'=>$before['elapsed_ms'],'after_ms'=>$after['elapsed_ms'],'before_php_mib'=>$before['peak_php_mib'],'after_php_mib'=>$after['peak_php_mib'],'before_sql_cpu_ms'=>$before['sql_cpu_ms'],'after_sql_cpu_ms'=>$after['sql_cpu_ms'],'before_logical_reads'=>$before['sql_logical_reads'],'after_logical_reads'=>$after['sql_logical_reads']];
}
foreach($records as $key=>$row){
    if(str_starts_with($key,'stress_v2-')||str_starts_with($key,'mixed_v3-')){
        if($row['workload']==='import_pipeline')continue;
        $expected=$read('final_v2-'.$row['workload'].'-1');
        $same=$expected['fingerprint']===$row['fingerprint'];
        if(!$same&&$row['workload']==='dashboard_monthly'){
            $proof=$read('monthly-regression');$evidence=$proof['concurrent_results'][$key]??[];
            $same=$proof['status']==='PASS'&&$proof['final_fingerprint']===$expected['fingerprint']&&($evidence['status']??null)==='PASS'&&($evidence['fingerprint']??null)===$row['fingerprint'];
        }
        if(!$same)$failures[]=$key.' concurrent result mismatch';
    }
}
$checks=[];
foreach(['integrity','coverage','locks','isolation','monthly-regression','post-concurrency'] as $name){$checks[$name]=$read($name);if($checks[$name]['status']!=='PASS')$failures[]=$name.' failed';}
foreach(['capacity','workflow'] as $name){$checks[$name]=$read($name);foreach($checks[$name] as $row)if($row['status']!=='PASS')$failures[]=$name.' failed';}
$status=$failures===[]?'PASS':'FAIL';
$summary=['status'=>$status,'failures'=>$failures,'resolved_failures'=>['mixed_v2 import lock failures'=>'mixed_v3: bounded writer wait 30 seconds; both imports passed','dashboard Monthly fingerprint'=>'monthly-regression: exact values and chart sequences; only provenance record order differed'],'comparisons'=>$comparisons,'batches'=>$batches,'checks'=>$checks];
file_put_contents($results.'/final-summary.json',json_encode($summary,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
$lines=["# Audit stabilitas NORA-PPC — 5 bulan",'',"Status akhir: **$status** untuk cakupan pengujian di bawah.",'',
'Database pengujian: `Nora_ppc_perf_20261228`. Database aktif `Nora_ppc` tidak menerima migration, fixture, atau transaksi pengujian. Verifikasi inventaris tabel, nama impor sintetis, dan indeks tambahan tersimpan di `isolation.json`.', '',
'Dataset final: 9 workbook asli November–Desember 2026 dan 12 workbook sintetis Januari–Maret 2027; 21 snapshot aktif, 42 worksheet, 29.660 kemunculan produk, 771.160 detail order. Masing-masing worksheet/snapshot mempertahankan struktur dan pola sumber. Qty/Cum sintetis dikalikan 1,05 / 0,95 / 1,10; SR Issue Date dan ETD digeser 28 / 56 / 91 hari.', '',
'Fixture awal memiliki header bulan shared-string yang belum bergeser. Kesalahan fixture diperbaiki melalui revisi impor resmi di database pengujian; data historis tetap ada. Hasil Monthly sebelum perbaikan tidak digunakan sebagai bukti akhir. Baseline `reference_v2` dan hasil akhir menggunakan snapshot final yang sama.', '',
'Monthly Summary memakai filter November–Maret, tetapi kolom yang memenuhi aturan bisnis adalah Desember–Maret. Anchor tanggal pada lima workbook asli November menunjuk bulan chart Desember. Data sumber dan aturan ini tidak diubah; bukti per worksheet ada di `coverage.json`.', '',
'## Sebelum dan sesudah optimasi', '',
'Baseline final memakai indeks sebelum migration, strategi join sebelumnya, serta indeks cell cache Monthly sebelumnya. Kedua sisi memakai PHP 512 MiB dan OPcache CLI aktif. Nilai di bawah merupakan satu pengukuran per workload, bukan SLA.', '',
'| Workload | Sebelum (detik) | Sesudah (detik) | PHP sebelum/sesudah (MiB) | SQL CPU sebelum/sesudah (ms) | Regresi hasil |',
'|---|---:|---:|---:|---:|---|'];
foreach($comparisons as $name=>$r)$lines[]=sprintf('| %s | %.3f | %.3f | %.0f / %.0f | %d / %d | %s |',$name,$r['before_ms']/1000,$r['after_ms']/1000,$r['before_php_mib'],$r['after_php_mib'],$r['before_sql_cpu_ms'],$r['after_sql_cpu_ms'],$r['status']);
$lines[]='';$lines[]='Regresi membandingkan hash hasil JSON dan seluruh bagian XLSX selain metadata `docProps`. Pada dashboard Monthly, perbedaan hash ditelusuri hingga dua record provenance yang bertukar urutan akibat GROUP BY tanpa ORDER BY. Pemeriksaan tambahan menormalkan hanya urutan `order_variance[*].comparison_sources`: seluruh nilai, tipe, label, dan urutan titik chart tetap sama secara ketat. Respons diagnosis juga harus cocok dengan fingerprint baseline/final yang sudah tersimpan. Tidak ada perubahan logika aplikasi untuk penyesuaian audit ini. Perbandingan XML Monthly memverifikasi nilai, formula, styles, merge, dan struktur worksheet tetap identik.';
$lines[]='';$lines[]='## Pengujian final';$lines[]='';
$lines[]='| Workload | Durasi proses (detik) | PHP peak (MiB) | OS working set peak (MiB) | PHP CPU (detik) | SQL CPU (ms) | Status |';
$lines[]='|---|---:|---:|---:|---:|---:|---|';
foreach($records as $key=>$r){if(!str_starts_with($key,'final_v2-')&&!str_starts_with($key,'exports_v2-'))continue;$lines[]=sprintf('| %s | %.3f | %.0f | %.1f | %.3f | %d | %s |',$r['workload'],$r['elapsed_ms']/1000,$r['peak_php_mib'],$r['process']['peak_working_set_mib'],$r['process']['php_cpu_ms']/1000,$r['sql_cpu_ms'],$r['status']);}
$lines[]='';$lines[]='| Skenario | Concurrency | Operasi | Wall time (detik) | Peak PHP gabungan OS (MiB) | Peak SQL OS (MiB) | Timeout |';
$lines[]='|---|---:|---:|---:|---:|---:|---:|';
foreach($batches as $label=>$b)$lines[]=sprintf('| %s | %d | %d | %.3f | %.1f | %.1f | %d |',$label,$b['concurrency'],count($b['records']),$b['wall_ms']/1000,$b['peak_combined_php_working_set_mib'],$b['peak_sql_working_set_mib'],count(array_filter($b['records'],fn($r)=>$r['timeout'])));
$lines[]='';$lines[]='Skenario campuran menjalankan dashboard Weekly, dashboard Monthly, impor lengkap sampai kalkulasi variance, dan export Summary. Impor di skenario campuran dibungkus rollback agar dataset pembanding tetap sama. Stress menjalankan 24 permintaan Weekly tanpa cache dengan maksimal 8 proses aktif. Dua export Weekly besar dijalankan bersamaan.';
$lines[]='';$lines[]='Dua kegagalan impor `mixed_v2` disebabkan batas tunggu exclusive lock 5 detik. Sesudah batas tunggu menjadi 30 detik, `mixed_v3` lulus 8/8 operasi; job commit impor masing-masing 7,473 dan 7,897 detik, di bawah deadline 55 detik. Bukti gagal lama tetap disimpan. Pengujian yang sebelumnya sudah PASS tidak dijalankan ulang pada tahap lanjutan.';
$lines[]='';$lines[]='SQL logical reads dan jumlah event query Laravel per workload tersedia pada JSON hasil; contoh before/after logical reads:';
$lines[]='';$lines[]='| Workload | Logical reads sebelum | Logical reads sesudah |';$lines[]='|---|---:|---:|';
foreach($comparisons as $name=>$r)$lines[]=sprintf('| %s | %d | %d |',$name,$r['before_logical_reads'],$r['after_logical_reads']);
$lines[]='';$lines[]='## Pemeriksaan tambahan';$lines[]='';
foreach(['integrity','coverage','locks','isolation'] as $name)$lines[]='- '.$name.': **'.$checks[$name]['status'].'**.';
$lines[]='- Integritas: jumlah produk/detail dan total Qty/Cum setiap workbook, seluruh metadata SR/ETD/bulan/minggu, serta 799.542 detail variance diperiksa.';
$lines[]='- Kapasitas: batas jumlah worksheet, luas worksheet, batas baris Excel, dan batas kolom Excel ditolak dengan validasi yang diharapkan.';
$lines[]='- Workflow: submit idempoten, redelivery job idempoten, publikasi file, serta jumlah byte dan SHA-256 download diuji pada jalur Weekly dan Monthly Summary.';
$lines[]='- Lock: dua shared reader dapat berjalan bersamaan; writer tetap eksklusif terhadap reader maupun writer lain.';
$lines[]='';$lines[]='## Perubahan dan batas operasional';$lines[]='';
$lines[]='- Migration baru menambah dua indeks baca laporan; hanya diterapkan pada database pengujian. Penerapan ke database aktif belum dilakukan.';
$lines[]='- Forecast vs Actual menggunakan hash join untuk mencegah nested-loop spool berulang. Predikat dan agregasi tidak berubah.';
$lines[]='- Pembaca dashboard/variance/summary memakai shared lock; penulis tetap memakai exclusive lock. Keduanya menunggu maksimal 30 detik, dengan deadline job impor tetap 55 detik.';
$lines[]='- Monthly menggunakan compact cell-offset cache. Batas worker export dinaikkan dari 384 menjadi 512 MiB; deadline pengujian tetap 300 detik. Baseline awal kedua export Weekly gagal alokasi memori pada 384 MiB; setelah perubahan keduanya berhasil.';
$lines[]='- Batas yang terbukti pada mesin ini: 8 pembaca bersamaan, 4 operasi campuran, dan 2 export Weekly besar bersamaan. Kapasitas di atas itu tidak diklaim. Tidak ada dependensi tambahan atau perubahan desain.';
$lines[]='';$lines[]='Pengukuran dilakukan pada service/controller dan job aplikasi melalui CLI, bukan load HTTP lewat browser/proxy. Database terisolasi memakai instance SQL dan host yang sama dengan aplikasi aktif; ini bukan simulasi mesin produksi terdedikasi. SQL CPU berasal dari sesi SQL masing-masing; working set SQL merupakan total proses instance. Nilai CPU proses SQL dari PowerShell tidak andal dan tidak digunakan. Query count/time dari Laravel tidak mencakup batch PDO langsung milik provider Weekly; CPU dan logical reads sesi tetap mencakupnya. RAM PHP berbeda dari working set OS, khususnya parsing XML. Tidak ada jaminan bebas timeout untuk beban di luar skenario yang diukur.';
$lines[]='';$lines[]='Bukti rinci lokal: `storage/performance/Nora_ppc_perf_20261228/results/final-summary.json`, JSON per workload, manifest fixture, workbook hasil, dan log diagnostik. Artefak data lokal dikecualikan dari Git.';
$lines[]='';$lines[]='Inventaris database aktif berubah karena aktivitas impor aplikasi lain sejak salinan awal; laporan ini tidak mengklaim jumlah baris aktif secara global tetap sama. Pemeriksaan isolasi menemukan nol impor sintetis, nol batch export audit, dan nol indeks audit di database aktif. Seluruh operasi audit yang menulis data memeriksa nama database pengujian sebelum berjalan.';
if($failures!==[]){$lines[]='';$lines[]='Kegagalan yang masih terbuka:';foreach($failures as $failure)$lines[]='- '.$failure;}
file_put_contents($root.'/docs/stability-audit-5-months.md',implode(PHP_EOL,$lines).PHP_EOL);
echo json_encode(['status'=>$status,'failures'=>$failures,'operations'=>count($records)]),PHP_EOL;
exit($status==='PASS'?0:1);
