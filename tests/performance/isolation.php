<?php
require __DIR__.'/bootstrap.php';
use Illuminate\Support\Facades\DB;

// This separate connection executes only the fixed SELECT statements below.
$source=config('database.connections.sqlsrv');$source['database']='Nora_ppc';
config(['database.connections.perf_source_readonly'=>$source]);
$connection=DB::connection('perf_source_readonly');
if($connection->scalar('SELECT DB_NAME()')!=='Nora_ppc')throw new RuntimeException('Unexpected source');
$after=$connection->select('SELECT t.name,SUM(p.rows) AS rows FROM sys.tables t JOIN sys.partitions p ON p.object_id=t.object_id AND p.index_id IN (0,1) GROUP BY t.name ORDER BY t.name');
$before=json_decode(file_get_contents($perfRoot.'/source-inventory-before.json'),true);
$expected=[];foreach($before as $row)$expected[$row['name']]=(int)$row['rows'];
$changes=[];foreach($after as $row)if(($expected[$row->name]??null)!==(int)$row->rows)$changes[$row->name]=['before'=>$expected[$row->name]??null,'after'=>(int)$row->rows];
$synthetic=(int)$connection->scalar("SELECT COUNT(*) FROM dbo.ImportBatches WHERE OriginalFileName LIKE 'synthetic-%'");
$indexes=(int)$connection->scalar("SELECT COUNT(*) FROM sys.indexes WHERE name IN ('IX_VarianceDetails_ComparableDate','IX_SnapshotOrderDetails_PeriodProducts')");
$testBatches=DB::table('dbo.ExportRequests')->where('Id','>=',346)->get(['FilterParameters'])->map(fn($r)=>json_decode($r->FilterParameters,true)['BatchId']??null)->filter()->unique()->values()->all();
$exportMatches=$testBatches===[]?0:$connection->table('dbo.ExportRequests')->whereIn('FilterParameters->BatchId',$testBatches)->count();
$newImports=$connection->select('SELECT Id,CarMakerId,OriginalFileName,SnapshotDate,Status,RegisterDate FROM dbo.ImportBatches WHERE Id>84 ORDER BY Id');
$result=['status'=>$synthetic===0&&$indexes===0&&$exportMatches===0?'PASS':'FAIL','active_database'=>'Nora_ppc','test_database'=>PERF_DATABASE,'row_count_changes'=>$changes,'synthetic_imports_in_active'=>$synthetic,'test_indexes_in_active'=>$indexes,'test_export_batches_in_active'=>$exportMatches,'other_active_imports'=>$newImports,'scope'=>'Audit isolation and absence of test artifacts. Active database has independent application activity; global row-count equality is not asserted.'];
file_put_contents($perfRoot.'/results/isolation.json',json_encode($result,JSON_PRETTY_PRINT));
echo json_encode($result),PHP_EOL;
exit($result['status']==='PASS'?0:1);
