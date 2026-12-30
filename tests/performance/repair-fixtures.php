<?php
require __DIR__.'/bootstrap.php';
use Illuminate\Support\Facades\DB;
use App\Support\Imports\OrderWorkbookReader;
use App\Support\Imports\OrderImport;
use App\Support\Imports\CommitOrderImport;
use App\Support\Variance\CalculateVariance;

$manifest=json_decode(file_get_contents($perfRoot.'/synthetic-manifest.json'),true);
if(!is_file($perfRoot.'/synthetic-manifest-v1.json'))copy($perfRoot.'/synthetic-manifest.json',$perfRoot.'/synthetic-manifest-v1.json');
$reader=app(OrderWorkbookReader::class);$actor=perfActor();$importer=app(OrderImport::class);
foreach($manifest as $name=>&$entry){
    if(($entry['fixture_revision']??1)===2)continue;
    $shift=(int)substr($entry['report_month'],5,2);
    $path=$perfRoot.'/fixtures/'.$name;
    $source=new ZipArchive;$source->open($perfRoot.'/fixtures/original-'.$entry['source_id'].'.xlsm');
    $strings=new DOMDocument;$strings->loadXML($source->getFromName('xl/sharedStrings.xml'),LIBXML_NONET);
    $dictionary=[];foreach($strings->getElementsByTagName('si') as $item)$dictionary[]=$item->textContent;
    $zip=new ZipArchive;$zip->open($path);
    for($i=0;$i<$zip->numFiles;$i++){
        $part=$zip->getNameIndex($i);if(!preg_match('~^xl/worksheets/sheet\d+\.xml$~',$part))continue;
        $original=new DOMDocument;$original->loadXML($source->getFromName($part),LIBXML_NONET);
        $ox=new DOMXPath($original);$months=[];
        foreach($ox->query('//*[local-name()="row"][@r="15"]/*[local-name()="c"]') as $cell){
            [$column]=PhpOffice\PhpSpreadsheet\Cell\Coordinate::coordinateFromString($cell->getAttribute('r'));
            if(PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($column)<11)continue;
            $value=$cell->getElementsByTagName('v')->item(0)?->nodeValue;
            if($cell->getAttribute('t')==='s')$value=$dictionary[(int)$value]??null;
            if(is_numeric($value)&&(int)$value>=1&&(int)$value<=12)$months[$cell->getAttribute('r')]=((int)$value-1+$shift)%12+1;
        }
        $xml=new DOMDocument;$xml->loadXML($zip->getFromName($part),LIBXML_NONET);$x=new DOMXPath($xml);
        foreach($x->query('//*[local-name()="row"][@r="15"]/*[local-name()="c"]') as $cell){
            if(!isset($months[$cell->getAttribute('r')]))continue;
            $cell->removeAttribute('t');$cell->getElementsByTagName('v')->item(0)->nodeValue=(string)$months[$cell->getAttribute('r')];
        }
        $zip->addFromString($part,$xml->saveXML());
    }
    $zip->close();$source->close();
    $data=$reader->read($path,$entry['snapshot_date']);
    foreach($data['sheets'] as $sheet){
        $first=reset($sheet['periods']);
        if($first['timeChartYear']!==2027||$first['timeChartMonth']!==$shift)throw new RuntimeException('Synthetic month/year mismatch: '.$name);
        foreach($sheet['periods'] as $period)if($period['timeChartYear']===null)throw new RuntimeException('Uncertain chart year');
    }
    unset($data);gc_collect_cycles();$started=hrtime(true);
    $batch=$importer->stage($actor,PERF_MAKER,$entry['snapshot_date'],new Illuminate\Http\UploadedFile($path,$name,null,null,true));
    if($batch->TotalErrors>0)throw new RuntimeException('Fixture validation failed');
    $importer->confirm($actor,$batch->Id,$entry['actual_until'],true,'Correct synthetic chart month header for stability audit');
    app()->call([new CommitOrderImport($batch->Id,$actor->Id),'handle']);
    $runs=DB::table('dbo.VarianceRuns as r')->join('dbo.SnapshotVersions as v','v.Id','=','r.LatestVersionId')->where('v.CarMakerId',PERF_MAKER)->where('r.IsCurrent',true)->whereIn('r.Status',['PENDING','PROCESSING'])->pluck('r.Id');
    foreach($runs as $id)app()->call([new CalculateVariance($id,PERF_MAKER,$actor->Id),'handle']);
    $batch->refresh();if($batch->Status!=='COMPLETED')throw new RuntimeException('Revision incomplete');
    $entry['superseded_batch_id']=$entry['batch_id'];$entry['batch_id']=$batch->Id;$entry['fixture_revision']=2;
    $entry['revision_ms']=(hrtime(true)-$started)/1e6;$entry['sha256']=hash_file('sha256',$path);
    file_put_contents($perfRoot.'/synthetic-manifest.json',json_encode($manifest,JSON_PRETTY_PRINT));
    echo $name,' metadata/revision PASS',PHP_EOL;
}
unset($entry);
