<?php
require __DIR__.'/bootstrap.php';
use App\Support\Exports\ExportManifest;
use App\Support\Exports\ExportFilter;
use App\Support\Exports\FirstOccurrence;
use App\Support\Audit\AuditService;
use App\Support\Audit\AuditContext;
use Illuminate\Support\Facades\DB;

$actor=perfActor();
$inputs=['customer_ids'=>[PERF_MAKER],'model_ids'=>[],'start_date'=>'2026-10-19','end_date'=>'2027-03-31','mode'=>'all'];
$manifest=[];
foreach(['ORDER','ORDER_VARIANCE','NEW_PRODUCT','NEW_ORDER'] as $type){
    $requests=app(ExportManifest::class)->create($actor,ExportFilter::fromArray($inputs+['report_type'=>$type]));
    foreach($requests as $request){
        app(AuditService::class)->runWithContext(new AuditContext($actor->User),function()use($request,$type){
            $request->forceFill(['FilterParameters'=>[...$request->FilterParameters,'ReportType'=>$type],
                'SourceReferences'=>[...$request->SourceReferences,...(in_array($type,FirstOccurrence::TYPES,true)?['FirstHistory'=>FirstOccurrence::history('2027-03-31')]:[])]])->saveOrFail();
        });
        $manifest[$type]=$request->Id;
    }
}
$manifest['versions']=DB::table('dbo.SnapshotVersions')->where('CarMakerId',PERF_MAKER)->where('IsActive',true)->where('IsDeleted',false)->orderBy('Id')->pluck('Id')->map(fn($id)=>(int)$id)->all();
$manifest['sql_pid']=(int)DB::selectOne("SELECT SERVERPROPERTY('ProcessID') AS pid")->pid;
file_put_contents($perfRoot.'/workloads.json',json_encode($manifest,JSON_PRETTY_PRINT));
echo json_encode($manifest),"\n";
