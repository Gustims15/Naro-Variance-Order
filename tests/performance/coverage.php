<?php
require __DIR__.'/bootstrap.php';
use Illuminate\Support\Facades\DB;

$cycles=DB::select("SELECT p.TimeChartYear,p.TimeChartMonth,COUNT(DISTINCT v.Id) AS snapshots,COUNT(DISTINCT w.Id) AS worksheets
    FROM dbo.SnapshotVersions v JOIN dbo.SnapshotWorksheets w ON w.SnapshotVersionId=v.Id
    JOIN dbo.SnapshotPeriods p ON p.SnapshotWorksheetId=w.Id AND p.PeriodOrder=1
    WHERE v.CarMakerId=? AND v.IsActive=1 AND v.IsDeleted=0
    GROUP BY p.TimeChartYear,p.TimeChartMonth ORDER BY p.TimeChartYear,p.TimeChartMonth",[PERF_MAKER]);
$months=array_map(fn($r)=>sprintf('%04d-%02d',$r->TimeChartYear,$r->TimeChartMonth),$cycles);
$totals=DB::selectOne('SELECT COUNT_BIG(*) AS details,COUNT(DISTINCT d.SnapshotProductId) AS products,COUNT(DISTINCT w.Id) AS worksheets,COUNT(DISTINCT v.Id) AS snapshots FROM dbo.SnapshotOrderDetails d JOIN dbo.SnapshotWorksheets w ON w.Id=d.SnapshotWorksheetId JOIN dbo.SnapshotVersions v ON v.Id=w.SnapshotVersionId WHERE v.CarMakerId=? AND v.IsActive=1 AND v.IsDeleted=0',[PERF_MAKER]);
$summary=['customer_ids'=>[PERF_MAKER],'model_ids'=>[],'families'=>[],'report_type'=>'MONTHLY_SUMMARY','start_period'=>'2026-11','end_period'=>'2027-03'];
$summary['snapshot_version_ids']=App\Support\Monthly\MonthlySummaryOptions::worksheets($summary)->get()->pluck('VersionId')->map(fn($id)=>(int)$id)->unique()->values()->all();
$reader=app(App\Support\Monthly\MonthlySummaryDataProvider::class);
$timeline=new ReflectionMethod($reader,'timeline');
[, $summaryMonths]=$timeline->invoke($reader,$summary,$summary['snapshot_version_ids']);
$sourceAnchors=DB::select('SELECT v.ImportBatchId,s.SnapshotDate,w.WorksheetName,p.TimeChartYear,p.TimeChartMonth,p.TimeChartWeek FROM dbo.SnapshotVersions v JOIN dbo.Snapshots s ON s.Id=v.SnapshotId JOIN dbo.SnapshotWorksheets w ON w.SnapshotVersionId=v.Id JOIN dbo.SnapshotPeriods p ON p.SnapshotWorksheetId=w.Id AND p.SrIssueDate=s.SnapshotDate WHERE v.ImportBatchId IN (69,70,71,72,73) ORDER BY v.ImportBatchId,w.WorksheetName');
// Original November files anchor at December under the unchanged source-date rule.
// The five-month filter must preserve that exclusion, rather than invent a November summary.
$summaryExpected=['2026-12','2027-01','2027-02','2027-03'];
$result=['status'=>$months===['2026-11','2026-12','2027-01','2027-02','2027-03']&&(int)$totals->snapshots===21&&$summaryMonths===$summaryExpected?'PASS':'FAIL','cycles'=>$cycles,'totals'=>$totals,'summary_months'=>$summaryMonths,'original_november_anchors'=>$sourceAnchors,'summary_note'=>'Five-month filter; November is excluded by original workbook anchors at December. Business rule and original data preserved.'];
file_put_contents($perfRoot.'/results/coverage.json',json_encode($result,JSON_PRETTY_PRINT));
echo json_encode($result),PHP_EOL;
exit($result['status']==='PASS'?0:1);
