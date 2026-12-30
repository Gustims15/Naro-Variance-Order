<?php

require __DIR__.'/bootstrap.php';
use Illuminate\Support\Facades\DB;
use App\Support\Imports\OrderImport;
use App\Support\Imports\OrderWorkbookReader;
use App\Support\Imports\CommitOrderImport;
use App\Support\Variance\CalculateVariance;
use Illuminate\Http\UploadedFile;

$actor = perfActor();
$sources = json_decode(file_get_contents($perfRoot.'/source-imports.json'), true);
$sources = array_values(array_filter($sources, fn ($row) => $row['Id'] >= 78));
$manifest = is_file($perfRoot.'/synthetic-manifest.json') ? json_decode(file_get_contents($perfRoot.'/synthetic-manifest.json'), true) : [];
$reader = app(OrderWorkbookReader::class);
$importer = app(OrderImport::class);
$queryCount = 0; $queryMs = 0;
DB::listen(function ($event) use (&$queryCount, &$queryMs) { $queryCount++; $queryMs += $event->time; });
foreach ([[1,28,'1.05'],[2,56,'0.95'],[3,91,'1.10']] as [$monthShift,$days,$factor]) {
    foreach ($sources as $source) {
        $name = 'synthetic-2027-'.str_pad((string)$monthShift,2,'0',STR_PAD_LEFT).'-'.$source['Id'].'.xlsm';
        if (isset($manifest[$name])) continue;
        $path = $perfRoot.'/fixtures/'.$name;
        copy($perfRoot.'/fixtures/original-'.$source['Id'].'.xlsm', $path);
        $zip = new ZipArchive; $zip->open($path);
        $strings = new DOMDocument;
        $strings->loadXML($zip->getFromName('xl/sharedStrings.xml'), LIBXML_NONET);
        $dictionary = [];
        foreach ($strings->getElementsByTagName('si') as $item) $dictionary[] = $item->textContent;
        for ($i=0; $i<$zip->numFiles; $i++) {
            $part = $zip->getNameIndex($i);
            if (! preg_match('~^xl/worksheets/sheet\d+\.xml$~', $part)) continue;
            $xml = new DOMDocument; $xml->loadXML($zip->getFromName($part), LIBXML_NONET);
            $xpath = new DOMXPath($xml);
            foreach ($xpath->query('//*[local-name()="c"]') as $cell) {
                $address = $cell->getAttribute('r');
                [$column,$row] = PhpOffice\PhpSpreadsheet\Cell\Coordinate::coordinateFromString($address);
                $column = PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($column);
                $value = $cell->getElementsByTagName('v')->item(0);
                if ($row === 15 && $column >= 11 && $value !== null && $cell->getAttribute('t') === 's') {
                    $month = $dictionary[(int) $value->nodeValue] ?? null;
                    if (is_numeric($month) && (int) $month >= 1 && (int) $month <= 12) {
                        $cell->removeAttribute('t');
                        $value->nodeValue = (string) (((int) $month - 1 + $monthShift) % 12 + 1);
                    }
                    continue;
                }
                if ($value === null || !is_numeric($value->nodeValue) || in_array($cell->getAttribute('t'),['s','b','e'],true)) continue;
                $raw = $value->nodeValue;
                if ($row < 20 && (float)$raw > 40000 && (float)$raw < 60000) {
                    $value->nodeValue = (string)((float)$raw+$days);
                } elseif ($row === 15 && $column >= 11 && (int)$raw>=1 && (int)$raw<=12) {
                    $value->nodeValue = (string)(((int)$raw-1+$monthShift)%12+1);
                } elseif ($row > 20 && $column>=6 && $column<=36) {
                    $value->nodeValue = bcmul($raw,$factor,3);
                    foreach (iterator_to_array($cell->getElementsByTagName('f')) as $formula) $cell->removeChild($formula);
                }
            }
            $zip->addFromString($part,$xml->saveXML());
        }
        $zip->close();
        $date = (new DateTimeImmutable($source['SnapshotDate']))->modify("+$days days")->format('Y-m-d');
        $actual = (new DateTimeImmutable($source['ActualUntilDate']))->modify("+$days days")->format('Y-m-d');
        $original = $reader->read($perfRoot.'/fixtures/original-'.$source['Id'].'.xlsm',$source['SnapshotDate']);
        $synthetic = $reader->read($path,$date);
        foreach ($original['sheets'] as $index=>$sheet) {
            $copy = $synthetic['sheets'][$index];
            $first = reset($copy['periods']);
            if ($first['timeChartYear'] !== 2027 || $first['timeChartMonth'] !== $monthShift) throw new RuntimeException('Synthetic report month differs');
            if ($sheet['name']!==$copy['name'] || count($sheet['products'])!==count($copy['products']) || count($sheet['periods'])!==count($copy['periods'])) throw new RuntimeException('Synthetic structure differs');
            foreach ($sheet['periods'] as $key=>$period) {
                foreach (['date','etd'] as $field) {
                    $expected=$period[$field]===null?null:(new DateTimeImmutable($period[$field]))->modify("+$days days")->format('Y-m-d');
                    if ($copy['periods'][$key][$field]!==$expected) throw new RuntimeException('Date pattern differs');
                }
            }
            foreach ($sheet['products'] as $p=>$product) {
                if ($product['product']!==$copy['products'][$p]['product']) throw new RuntimeException('Product identity differs');
                foreach ($product['details'] as $key=>$detail) {
                    foreach ([0,1] as $field) {
                        if ($detail[$field]!==null && bccomp(bcmul($detail[$field],$factor,3),$copy['products'][$p]['details'][$key][$field],3)!==0) throw new RuntimeException('Qty/Cum pattern differs');
                    }
                }
            }
        }
        unset($original,$synthetic); gc_collect_cycles(); memory_reset_peak_usage();
        $queryCount=0; $queryMs=0; $started=hrtime(true);
        $batch=$importer->stage($actor,PERF_MAKER,$date,new UploadedFile($path,$name,null,null,true));
        if ($batch->TotalErrors>0) throw new RuntimeException('Synthetic import validation failed: '.$batch->Id);
        $stageMs=(hrtime(true)-$started)/1e6;
        $importer->confirm($actor,$batch->Id,$actual,true,null);
        app()->call([new CommitOrderImport($batch->Id,$actor->Id),'handle']);
        $runs=DB::table('dbo.VarianceRuns')->where('IsCurrent',true)->whereIn('Status',['PENDING','PROCESSING'])->orderBy('Id')->get();
        foreach($runs as $run) app()->call([new CalculateVariance($run->Id,PERF_MAKER,$actor->Id),'handle']);
        $batch->refresh();
        if($batch->Status!=='COMPLETED')throw new RuntimeException('Import did not complete');
        $manifest[$name]=['source_id'=>$source['Id'],'report_month'=>'2027-'.str_pad((string)$monthShift,2,'0',STR_PAD_LEFT),'shift_days'=>$days,'qty_cum_factor'=>$factor,'snapshot_date'=>$date,'actual_until'=>$actual,'batch_id'=>$batch->Id,'worksheets'=>$batch->TotalWorksheets,'products'=>$batch->TotalProducts,'stage_ms'=>$stageMs,'total_ms'=>(hrtime(true)-$started)/1e6,'queries'=>$queryCount,'sql_ms'=>$queryMs,'peak_mib'=>memory_get_peak_usage(true)/1048576,'sha256'=>hash_file('sha256',$path)];
        file_put_contents($perfRoot.'/synthetic-manifest.json',json_encode($manifest,JSON_PRETTY_PRINT));
        echo $name,' ',round($manifest[$name]['total_ms']),'ms ', $batch->TotalProducts," products PASS\n";
    }
}
echo "Synthetic seed complete: ".count($manifest)." workbooks.\n";
