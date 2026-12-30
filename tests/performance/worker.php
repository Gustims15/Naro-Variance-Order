<?php
require __DIR__.'/bootstrap.php';
use Illuminate\Support\Facades\DB;

$workload=$argv[1]??'dashboard_weekly';
$label=$argv[2]??'baseline';
$iteration=$argv[3]??'0';
if(!preg_match('/^[a-zA-Z0-9_-]+$/',$label.$iteration.$workload))throw new RuntimeException('Invalid result name');
if(($argv[4]??'')==='reference'){
    // Isolated copies of the pre-optimization execution paths; never replace application files.
    foreach(['Dashboard/DashboardRead.php','Monthly/MonthlyExcelReportGenerator.php'] as $relative){
        $source=file_get_contents(base_path('app/Support/'.$relative));
        $source=str_replace(".' OPTION (HASH JOIN)'",".''",$source);
        $source=str_replace('compactOffsets: true','compactOffsets: false',$source);
        $copy=$perfRoot.'/results/reference-'.getmypid().'-'.basename($relative);
        file_put_contents($copy,$source);
        try{require $copy;}finally{unlink($copy);}
    }
}
$manifest=json_decode(file_get_contents($perfRoot.'/workloads.json'),true);
$actor=perfActor();
Illuminate\Support\Facades\Auth::setUser($actor);
$filters=['customer_ids'=>[PERF_MAKER],'model_ids'=>[],'families'=>[],'cv_ids'=>[],'start_period'=>'2026-11','end_period'=>'2027-03','snapshot_version_ids'=>$manifest['versions']];
$summary=$filters;unset($summary['cv_ids']);$summary['report_type']='MONTHLY_SUMMARY';
$summary['snapshot_version_ids']=App\Support\Monthly\MonthlySummaryOptions::worksheets($summary)
    ->get()->pluck('VersionId')->map(fn($id)=>(int)$id)->unique()->values()->all();
$queries=0;$sqlMs=0;$groups=[];$active=false;
DB::listen(function($event)use(&$queries,&$sqlMs,&$groups,&$active){
    if(!$active)return;
    $queries++;$sqlMs+=$event->time;
    $key=hash('sha256',$event->sql);
    $groups[$key]??=['count'=>0,'ms'=>0,'sql'=>substr(preg_replace('/\s+/',' ',$event->sql),0,800)];
    $groups[$key]['count']++;$groups[$key]['ms']+=$event->time;
});
$session=fn()=>DB::selectOne('SELECT cpu_time,logical_reads,reads,writes FROM sys.dm_exec_sessions WHERE session_id=@@SPID');
$before=$session();gc_collect_cycles();memory_reset_peak_usage();$active=true;$started=hrtime(true);$result=null;$artifact=null;$status='PASS';$error=null;$phases=[];
try{
    if($workload==='dashboard_weekly'){
        // Public dashboard allows at most 12 weeks; exercise overlapping windows covering five report months.
        $result=[];foreach([['2026-10-19','2027-01-10'],['2027-01-04','2027-03-28']]as[$start,$end])$result[]=app(App\Support\Dashboard\DashboardRead::class)->weekly(PERF_MAKER,null,$start,$end);
    }elseif($workload==='dashboard_monthly'){
        $result=[];foreach(['2026-11','2026-12','2027-01','2027-02','2027-03']as$month)$result[]=app(App\Support\Dashboard\DashboardRead::class)->monthly($actor,PERF_MAKER,null,$month);
    }elseif($workload==='dashboard_endpoint'){
        $request=Illuminate\Http\Request::create('/dashboard','GET',['dashboard_data'=>'summary','mode'=>'weekly','customer_id'=>PERF_MAKER,'start'=>'2027-01-04','end'=>'2027-03-28']);
        $request->setUserResolver(fn()=>$actor);
        $response=app()->call([app(App\Http\Controllers\DashboardController::class),'index'],['request'=>$request]);
        if($response->getStatusCode()!==200)throw new RuntimeException('Dashboard response failed');
        $result=$response->getData(true);
    }elseif($workload==='import_preview'){
        $path=$perfRoot.'/fixtures/synthetic-2027-03-81.xlsm';
        $batch=app(App\Support\Imports\OrderImport::class)->stage($actor,PERF_MAKER,'2027-03-22',new Illuminate\Http\UploadedFile($path,basename($path),null,null,true));
        if($batch->TotalErrors>0)throw new RuntimeException('Import preview errors');
        $result=['products'=>$batch->TotalProducts,'worksheets'=>$batch->TotalWorksheets,'warnings'=>$batch->TotalWarnings];
    }elseif($workload==='import_pipeline'){
        // Roll back the published snapshot so all comparison runs retain the same five-month data.
        DB::beginTransaction();
        try {
            $path=$perfRoot.'/fixtures/synthetic-2027-03-81.xlsm';
            $importer=app(App\Support\Imports\OrderImport::class);
            $phaseStarted=hrtime(true);
            $batch=$importer->stage($actor,PERF_MAKER,'2027-03-22',new Illuminate\Http\UploadedFile($path,basename($path),null,null,true));
            $importer->confirm($actor,$batch->Id,'2027-03-15',true,'Isolated concurrency audit');
            $phases['preview_confirm_ms']=(hrtime(true)-$phaseStarted)/1e6;
            $phaseStarted=hrtime(true);
            app()->call([new App\Support\Imports\CommitOrderImport($batch->Id,$actor->Id),'handle']);
            $phases['commit_job_ms']=(hrtime(true)-$phaseStarted)/1e6;
            if($phases['commit_job_ms']>App\Support\Queue\QueuedOperation::TIMEOUT*1000)throw new RuntimeException('Import exceeded its job deadline');
            $phaseStarted=hrtime(true);
            $runs=DB::table('dbo.VarianceRuns as r')->join('dbo.SnapshotVersions as v','v.Id','=','r.LatestVersionId')
                ->where('v.CarMakerId',PERF_MAKER)->where('r.IsCurrent',true)->whereIn('r.Status',['PENDING','PROCESSING'])->pluck('r.Id');
            foreach($runs as $id) app()->call([new App\Support\Variance\CalculateVariance($id,PERF_MAKER,$actor->Id),'handle']);
            $phases['variance_ms']=(hrtime(true)-$phaseStarted)/1e6;
            $batch->refresh();
            if($batch->Status!=='COMPLETED')throw new RuntimeException('Import pipeline incomplete');
            $result=['status'=>$batch->Status,'products'=>$batch->TotalProducts,'worksheets'=>$batch->TotalWorksheets];
        } finally {
            DB::rollBack();
        }
    }elseif($workload==='monthly_data'){
        $result=app(App\Support\Monthly\MonthlyReportDataProvider::class)->aggregate($actor,$filters);
    }elseif($workload==='summary_data'){
        $result=app(App\Support\Monthly\MonthlySummaryDataProvider::class)->aggregate($actor,$summary);
    }elseif($workload==='export_monthly'){
        $artifact=app(App\Support\Monthly\MonthlyExcelReportGenerator::class)->generate($actor,$filters);
    }elseif($workload==='export_summary'){
        $artifact=app(App\Support\Monthly\MonthlySummaryExcelReportGenerator::class)->generate($actor,$summary);
    }elseif(str_starts_with($workload,'export_')){
        $type=substr($workload,7);
        $artifact=app(App\Support\Exports\ExcelReportGenerator::class)->generate($actor,$manifest[$type],$type);
    }else throw new RuntimeException('Unknown workload');
}catch(Throwable $exception){$status='FAIL';$error=get_class($exception).': '.$exception->getMessage();}
$elapsed=(hrtime(true)-$started)/1e6;$active=false;$peak=memory_get_peak_usage(true)/1048576;$after=$session();
$fingerprint=null;$artifactInfo=null;
if($status==='PASS'){
    if($artifact!==null){
        $path=App\Support\Exports\ExportFiles::path($artifact['FilePath']);$zip=new ZipArchive;
        if($zip->open($path,ZipArchive::CHECKCONS)!==true)throw new RuntimeException('Invalid XLSX archive');
        $parts=[];$sheetCount=0;$cells=0;
        for($i=0;$i<$zip->numFiles;$i++){
            $name=$zip->getNameIndex($i);
            if(str_starts_with($name,'docProps/'))continue;
            $stream=$zip->getStream($name);$hash=hash_init('sha256');$tail='';
            $isSheet=preg_match('~^xl/worksheets/sheet\d+\.xml$~',$name)===1;
            if($isSheet)$sheetCount++;
            while(!feof($stream)){
                $chunk=fread($stream,65536);hash_update($hash,$chunk);
                if($isSheet){$cells+=substr_count($tail.$chunk,'<c ');$tail=substr($chunk,-2);}
            }
            fclose($stream);$parts[$name]=hash_final($hash);
        }
        $zip->close();ksort($parts);$fingerprint=hash('sha256',json_encode($parts));
        $artifactInfo=['path'=>$path,'bytes'=>filesize($path),'sheets'=>$sheetCount,'cells'=>$cells];
        file_put_contents($perfRoot.'/results/'.$label.'-'.$workload.'-'.$iteration.'-parts.json',json_encode($parts));
    }else{
        $encoded=json_encode($result,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
        $fingerprint=hash('sha256',$encoded);
        if($workload==='dashboard_monthly')file_put_contents($perfRoot.'/results/'.$label.'-'.$workload.'-'.$iteration.'-data.json',$encoded);
    }
}
uasort($groups,fn($a,$b)=>$b['ms']<=>$a['ms']);
$record=['label'=>$label,'workload'=>$workload,'iteration'=>$iteration,'pid'=>getmypid(),'status'=>$status,'elapsed_ms'=>$elapsed,'peak_php_mib'=>$peak,'sql_queries'=>$queries,'sql_event_ms'=>$sqlMs,'sql_cpu_ms'=>(int)$after->cpu_time-(int)$before->cpu_time,'sql_logical_reads'=>(int)$after->logical_reads-(int)$before->logical_reads,'sql_reads'=>(int)$after->reads-(int)$before->reads,'sql_writes'=>(int)$after->writes-(int)$before->writes,'fingerprint'=>$fingerprint,'artifact'=>$artifactInfo,'top_queries'=>array_slice($groups,0,8),'error'=>$error];
$record['phases']=$phases;
file_put_contents($perfRoot.'/results/'.$label.'-'.$workload.'-'.$iteration.'.json',json_encode($record,JSON_PRETTY_PRINT|JSON_INVALID_UTF8_SUBSTITUTE));
echo json_encode(array_diff_key($record,['top_queries'=>true,'artifact'=>true])),"\n";
exit($status==='PASS'?0:1);
