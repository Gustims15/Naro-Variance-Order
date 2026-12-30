<?php
require __DIR__.'/bootstrap.php';
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use App\Support\Imports\OrderWorkbookReader;
use Illuminate\Validation\ValidationException;

$records=[];
foreach(['sheet-count','sheet-area'] as $case){
    $book=new Spreadsheet;
    if($case==='sheet-count')for($i=1;$i<33;$i++)$book->createSheet()->setTitle('Test'.$i);
    else $book->getActiveSheet()->setCellValue('XFD1048576','capacity probe');
    $path=$perfRoot.'/fixtures/capacity-'.$case.'.xlsx';
    (new Xlsx($book))->save($path);$book->disconnectWorksheets();
    $started=hrtime(true);$rejected=false;
    try{app(OrderWorkbookReader::class)->read($path,'2027-03-22');}
    catch(ValidationException $e){$rejected=str_contains(implode(' ',array_merge(...array_values($e->errors()))),'kapasitas');}
    $records[]=['case'=>$case,'status'=>$rejected?'PASS':'FAIL','expected'=>'validation rejection before cell loading','elapsed_ms'=>(hrtime(true)-$started)/1e6];
}
$reflection=new ReflectionMethod(App\Support\Exports\ExcelReportGenerator::class,'capacity');
$generator=app(App\Support\Exports\ExcelReportGenerator::class);
foreach([['rows'=>1048577,'columns'=>[]],['rows'=>1,'columns'=>array_fill(0,16377,'period')]]as$i=>$model){
    $rejected=false;
    try{$reflection->invoke($generator,[$model]);}catch(App\Support\Exports\ExportRejected){$rejected=true;}
    $records[]=['case'=>'excel-'.($i===0?'rows':'columns'),'status'=>$rejected?'PASS':'FAIL','expected'=>'capacity rejection'];
}
file_put_contents($perfRoot.'/results/capacity.json',json_encode($records,JSON_PRETTY_PRINT));
echo json_encode($records),"\n";
exit(in_array('FAIL',array_column($records,'status'),true)?1:0);
