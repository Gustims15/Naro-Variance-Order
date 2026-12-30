<?php
require __DIR__.'/bootstrap.php';
use Illuminate\Support\Facades\DB;

$expected=json_decode(file_get_contents($perfRoot.'/workloads.json'),true)['versions'];
$actual=DB::table('dbo.SnapshotVersions')->where('CarMakerId',PERF_MAKER)->where('IsActive',true)->where('IsDeleted',false)->orderBy('Id')->pluck('Id')->map(fn($id)=>(int)$id)->all();
$details=(int)DB::scalar('SELECT COUNT_BIG(*) FROM dbo.SnapshotOrderDetails d JOIN dbo.SnapshotWorksheets w ON w.Id=d.SnapshotWorksheetId JOIN dbo.SnapshotVersions v ON v.Id=w.SnapshotVersionId WHERE v.CarMakerId=? AND v.IsActive=1 AND v.IsDeleted=0',[PERF_MAKER]);
$pending=(int)DB::scalar("SELECT COUNT(*) FROM dbo.VarianceRuns r JOIN dbo.SnapshotVersions v ON v.Id=r.LatestVersionId WHERE v.CarMakerId=? AND r.IsCurrent=1 AND r.Status<>'COMPLETED'",[PERF_MAKER]);
$extra=(int)DB::table('dbo.Snapshots')->where('CarMakerId',PERF_MAKER)->where('SnapshotDate','2027-03-22')->count();
$indexes=(int)DB::scalar("SELECT COUNT(*) FROM sys.indexes WHERE name IN ('IX_VarianceDetails_ComparableDate','IX_SnapshotOrderDetails_PeriodProducts')");
$checks=['same_pinned_versions'=>$actual===$expected,'same_detail_count'=>$details===771160,'all_current_variance_complete'=>$pending===0,'rolled_back_import_absent'=>$extra===0,'test_indexes_restored'=>$indexes===2];
$result=['status'=>in_array(false,$checks,true)?'FAIL':'PASS','checks'=>$checks,'active_versions'=>$actual,'detail_count'=>$details,'database'=>PERF_DATABASE];
file_put_contents($perfRoot.'/results/post-concurrency.json',json_encode($result,JSON_PRETTY_PRINT));
echo json_encode($result),PHP_EOL;
exit($result['status']==='PASS'?0:1);
