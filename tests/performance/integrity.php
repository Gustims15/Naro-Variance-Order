<?php
require __DIR__.'/bootstrap.php';
use Illuminate\Support\Facades\DB;

$original=json_decode(file_get_contents($perfRoot.'/source-imports.json'),true);
$synthetic=json_decode(file_get_contents($perfRoot.'/synthetic-manifest.json'),true);
$sources=[];
foreach($original as $row)$sources[]=['batch_id'=>$row['Id'],'date'=>$row['SnapshotDate'],'path'=>$perfRoot.'/fixtures/original-'.$row['Id'].'.xlsm'];
foreach($synthetic as $name=>$row)$sources[]=['batch_id'=>$row['batch_id'],'date'=>$row['snapshot_date'],'path'=>$perfRoot.'/fixtures/'.$name,'report_month'=>$row['report_month']];
$records=[];$failed=false;
foreach($sources as $source){
    $data=app(App\Support\Imports\OrderWorkbookReader::class)->read($source['path'],$source['date']);
    $expectedProducts=0;$expectedDetails=0;$expectedQty='0';$expectedCum='0';
    foreach($data['sheets'] as $sheet)foreach($sheet['products'] as $product){
        $expectedProducts++;foreach($product['details'] as $detail){$expectedDetails++;if($detail[0]!==null)$expectedQty=bcadd($expectedQty,$detail[0],3);if($detail[1]!==null)$expectedCum=bcadd($expectedCum,$detail[1],3);}
    }
    $actual=DB::selectOne('SELECT COUNT_BIG(*) AS details,COUNT(DISTINCT d.SnapshotProductId) AS products,SUM(d.OriginalQty) AS qty,SUM(d.OriginalCum) AS cum
        FROM dbo.SnapshotOrderDetails d JOIN dbo.SnapshotWorksheets w ON w.Id=d.SnapshotWorksheetId JOIN dbo.SnapshotVersions v ON v.Id=w.SnapshotVersionId WHERE v.ImportBatchId=?',[$source['batch_id']]);
    $pass=$expectedProducts===(int)$actual->products&&$expectedDetails===(int)$actual->details&&bccomp($expectedQty,$actual->qty??'0',3)===0&&bccomp($expectedCum,$actual->cum??'0',3)===0;
    $periods=DB::table('dbo.SnapshotPeriods as p')->join('dbo.SnapshotWorksheets as w','w.Id','=','p.SnapshotWorksheetId')->join('dbo.SnapshotVersions as v','v.Id','=','w.SnapshotVersionId')
        ->where('v.ImportBatchId',$source['batch_id'])->get(['w.WorksheetName','p.SourceColumnNumber','p.SrIssueDate','p.EtdPort','p.TimeChartYear','p.TimeChartMonth','p.TimeChartWeek']);
    $byCell=[];foreach($periods as $p)$byCell[$p->WorksheetName.':'.$p->SourceColumnNumber]=$p;
    $metadata=true;
    foreach($data['sheets'] as $sheet){
        if(isset($source['report_month'])){
            $first=reset($sheet['periods']);
            $metadata=$metadata&&sprintf('%04d-%02d',$first['timeChartYear'],$first['timeChartMonth'])===$source['report_month'];
        }
        foreach($sheet['periods'] as $column=>$p){
            $stored=$byCell[$sheet['name'].':'.$column]??null;
            if($stored===null){$metadata=false;continue;}
            foreach(['date'=>'SrIssueDate','etd'=>'EtdPort','timeChartYear'=>'TimeChartYear','timeChartMonth'=>'TimeChartMonth','timeChartWeek'=>'TimeChartWeek'] as $key=>$field){
                $expected=$p[$key]??null;$value=$stored->$field;
                if($key==='date'||$key==='etd')$value=$value===null?null:substr($value,0,10);
                elseif($value!==null)$value=(int)$value;
                $metadata=$metadata&&$expected===$value;
            }
        }
    }
    $pass=$pass&&$metadata;
    $failed=$failed||!$pass;
    $records[]=['batch_id'=>$source['batch_id'],'status'=>$pass?'PASS':'FAIL','period_metadata'=>$metadata,'products'=>$expectedProducts,'details'=>$expectedDetails,'qty'=>$expectedQty,'cum'=>$expectedCum,'database'=>$actual];
    echo $source['batch_id'],' ',($pass?'PASS':'FAIL'),"\n";
}
$variance=DB::selectOne("SELECT COUNT_BIG(*) AS checked, SUM(CASE WHEN d.VarianceQty IS NOT NULL AND (latest.OriginalQty IS NULL OR (r.Classification = 'NEW_ORDER' AND d.VarianceQty <> latest.OriginalQty) OR (r.Classification <> 'NEW_ORDER' AND (old.OriginalQty IS NULL OR d.VarianceQty <> latest.OriginalQty-old.OriginalQty))) THEN 1 ELSE 0 END) AS qty_errors,
    SUM(CASE WHEN d.VarianceCum IS NOT NULL AND (old.OriginalCum IS NULL OR latest.OriginalCum IS NULL OR d.VarianceCum <> latest.OriginalCum-old.OriginalCum) THEN 1 ELSE 0 END) AS cum_errors
    FROM dbo.VarianceDetails d JOIN dbo.VarianceResults r ON r.Id=d.VarianceResultId JOIN dbo.VarianceRuns run ON run.Id=r.VarianceRunId JOIN dbo.SnapshotVersions v ON v.Id=run.LatestVersionId
    LEFT JOIN dbo.SnapshotOrderDetails old ON old.Id=d.PreviousOrderDetailId LEFT JOIN dbo.SnapshotOrderDetails latest ON latest.Id=d.LatestOrderDetailId
    WHERE v.CarMakerId=? AND run.IsCurrent=1",[PERF_MAKER]);
$failed=$failed||(int)$variance->qty_errors!==0||(int)$variance->cum_errors!==0;
$report=['status'=>$failed?'FAIL':'PASS','workbooks'=>$records,'variance'=>$variance,'current_runs'=>DB::table('dbo.VarianceRuns as r')->join('dbo.SnapshotVersions as v','v.Id','=','r.LatestVersionId')->where('v.CarMakerId',PERF_MAKER)->where('r.IsCurrent',true)->selectRaw('r.Status,COUNT(*) AS total')->groupBy('r.Status')->get()];
file_put_contents($perfRoot.'/results/integrity.json',json_encode($report,JSON_PRETTY_PRINT));
echo json_encode(['status'=>$report['status'],'variance'=>$variance]),"\n";exit($failed?1:0);
