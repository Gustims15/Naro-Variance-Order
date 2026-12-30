<?php
require __DIR__.'/bootstrap.php';

use App\Support\Exports\ExportWorkflow;
use App\Support\Exports\GenerateExportBatch;
use App\Support\Exports\ExportDownload;
use Illuminate\Support\Facades\DB;

$actor=perfActor();
$workflow=app(ExportWorkflow::class);
$results=[];
foreach(['NEW_PRODUCT','MONTHLY_SUMMARY'] as $type){
    $input=['customer_ids'=>[PERF_MAKER],'model_ids'=>[],'submission_key'=>bin2hex(random_bytes(16)),'report_type'=>$type];
    $input += $type==='NEW_PRODUCT'
        ? ['start_date'=>'2026-10-19','end_date'=>'2027-03-31','mode'=>'all']
        : ['report_period'=>'monthly','start_period'=>'2026-11','end_period'=>'2027-03','families'=>[]];
    $started=hrtime(true);
    $batch=$workflow->submit($actor,$input);
    if($workflow->submit($actor,$input)!==$batch)throw new RuntimeException('Submission is not idempotent');
    $steps=0;
    while($steps++<5){
        $first=$workflow->authorizedBatch($actor,$batch)->first();
        if(isset($first->SourceReferences['BatchArtifact']))break;
        $ticket=DB::table('dbo.jobs')->where('queue','export')->where('payload','like','%'.$batch.'%')->orderByDesc('id')->first();
        if($ticket===null)throw new RuntimeException('Missing isolated workflow ticket');
        $payload=json_decode($ticket->payload,true,512,JSON_THROW_ON_ERROR);
        $job=unserialize($payload['data']['command'],['allowed_classes'=>[GenerateExportBatch::class]]);
        if(!$job instanceof GenerateExportBatch || $job->batchId!==$batch)throw new RuntimeException('Unexpected job');
        app()->call([$job,'handle']);
        // Redelivery of the completed stage must be harmless.
        app()->call([$job,'handle']);
        DB::table('dbo.jobs')->where('id',$ticket->id)->delete();
    }
    $first=$workflow->authorizedBatch($actor,$batch)->first();
    if($first->Status!=='COMPLETED'||!isset($first->SourceReferences['BatchArtifact']))throw new RuntimeException('Export workflow incomplete');
    $response=app(ExportDownload::class)->response($actor,$batch,'perf-'.bin2hex(random_bytes(8)));
    $bytes=0;$hash=hash_init('sha256');
    ob_start(function($chunk)use(&$bytes,$hash){$bytes+=strlen($chunk);hash_update($hash,$chunk);return '';},65536);
    try{$response->sendContent();}finally{ob_end_flush();}
    $first->refresh();
    $path=App\Support\Exports\ExportFiles::path($first->SourceReferences['BatchArtifact']['FilePath']);
    $pass=$bytes===filesize($path)&&hash_final($hash)===hash_file('sha256',$path)&&($first->SourceReferences['DownloadState']??null)==='SENT';
    $results[]=['type'=>$type,'status'=>$pass?'PASS':'FAIL','elapsed_ms'=>(hrtime(true)-$started)/1e6,'bytes'=>$bytes,'stages'=>$steps-1,'idempotent_submit'=>true,'idempotent_redelivery'=>true];
    echo $type,' ',($pass?'PASS':'FAIL'),PHP_EOL;
}
file_put_contents($perfRoot.'/results/workflow.json',json_encode($results,JSON_PRETTY_PRINT));
exit(in_array('FAIL',array_column($results,'status'),true)?1:0);
