<?php

// The only entry point allowed to connect to the source: catalog reads and COPY_ONLY backup.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
restore_exception_handler();
$source = Illuminate\Support\Facades\DB::connection();
if ($source->selectOne('SELECT DB_NAME() AS name')->name !== 'Nora_ppc') throw new RuntimeException('Unexpected source');
$target = 'Nora_ppc_perf_20261228';
if ($source->selectOne('SELECT DB_ID(?) AS id', [$target])->id !== null) throw new RuntimeException('Test database already exists; refusing to overwrite');
$paths = $source->selectOne("SELECT CAST(SERVERPROPERTY('InstanceDefaultDataPath') AS nvarchar(4000)) AS data_path, CAST(SERVERPROPERTY('InstanceDefaultLogPath') AS nvarchar(4000)) AS log_path");
$files = $source->select('SELECT name,type_desc FROM sys.database_files');
$imports = $source->select("SELECT b.Id,b.FilePath,b.OriginalFileName,b.SnapshotDate,v.ActualUntilDate FROM dbo.ImportBatches b JOIN dbo.SnapshotVersions v ON v.ImportBatchId=b.Id WHERE b.CarMakerId=4 AND b.Status='COMPLETED' AND b.IsDeleted=0 AND v.IsActive=1 AND v.IsDeleted=0 ORDER BY b.SnapshotDate");
$root = base_path('storage/performance/'.$target);
mkdir($root.'/fixtures', 0700, true);
foreach ($imports as $import) {
    $path = storage_path('app/private/'.$import->FilePath);
    if (! is_file($path)) throw new RuntimeException('Original workbook missing: '.$import->Id);
    copy($path, $root.'/fixtures/original-'.$import->Id.'.xlsm');
}
file_put_contents($root.'/source-imports.json', json_encode($imports, JSON_PRETTY_PRINT));
$inventory = $source->select('SELECT t.name, SUM(p.rows) AS rows FROM sys.tables t JOIN sys.partitions p ON p.object_id=t.object_id AND p.index_id IN (0,1) GROUP BY t.name ORDER BY t.name');
file_put_contents($root.'/source-inventory-before.json', json_encode($inventory, JSON_PRETTY_PRINT));
$quote = fn ($value) => "N'".str_replace("'", "''", $value)."'";
$backup = $paths->data_path.$target.'_seed.bak';
$execute = static function (string $sql) use ($source): void {
    $statement = $source->getPdo()->query($sql);
    while ($statement->nextRowset()) {}
    $statement->closeCursor();
};
$execute('BACKUP DATABASE [Nora_ppc] TO DISK = '.$quote($backup).' WITH COPY_ONLY, CHECKSUM');
$moves = [];
foreach ($files as $i => $file) {
    $destination = ($file->type_desc === 'LOG' ? $paths->log_path : $paths->data_path).$target.'_'.$i.($file->type_desc === 'LOG' ? '.ldf' : '.mdf');
    $moves[] = 'MOVE '.$quote($file->name).' TO '.$quote($destination);
}
$execute('RESTORE DATABASE ['.$target.'] FROM DISK = '.$quote($backup).' WITH '.implode(', ', $moves).', RECOVERY, CHECKSUM');
echo "Created isolated database $target and copied ".count($imports)." source workbooks.\n";
