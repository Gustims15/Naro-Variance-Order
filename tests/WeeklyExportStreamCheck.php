<?php

use App\Support\Exports\ExcelReportGenerator;
use App\Support\Exports\ExportDataProvider;
use App\Support\Exports\WeeklyEndpointVariance;
use App\Support\Exports\WeeklyQuantityStream;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as Reader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

require dirname(__DIR__).'/vendor/autoload.php';

function buildWeekly(string $file, string $type, bool $fast): array
{
    $generator = new ExcelReportGenerator(new ExportDataProvider);
    $limit = ini_parse_quantity((string) ini_get('memory_limit'));
    (new ReflectionProperty($generator, 'memoryLimit'))->setValue($generator, $limit);
    $write = new ReflectionMethod($generator, 'write');
    $book = new Spreadsheet;
    $book->removeSheetByIndex(0);
    $stream = $fast ? new WeeklyQuantityStream(dirname($file)) : null;
    $input = tmpfile();
    $models = [];
    $versions = [
        ['SnapshotVersionId' => 1, 'SnapshotDate' => '2026-11-02', 'ActualUntilDate' => null],
        ['SnapshotVersionId' => 2, 'SnapshotDate' => '2026-11-09', 'ActualUntilDate' => '2026-11-09'],
    ];
    try {
        foreach ([1, 2] as $model) {
            $columns = [];
            for ($i = 0; $i < 28; $i++) {
                $columns['K'.$i] = ['etd' => sprintf('2026-12-%02d', $i + 1)];
            }
            $models[$model] = ['name' => 'Model '.$model, 'columns' => $columns, 'endpoints' => WeeklyEndpointVariance::endpoints($versions)];
            for ($p = 0; $p < 24; $p++) {
                foreach ($versions as $v) {
                    $id = $v['SnapshotVersionId'];
                    for ($i = 27; $i >= 0; $i--) {
                        foreach (($p % 2 ? [0, 1] : [0]) as $lane) {
                            $row = $v + [
                                '_product' => "$model-$p", '_pair' => "$model-$p-$id", '_lane' => $lane,
                                '_column' => 'K'.$i, '_isOrder' => true, 'CarModelId' => $model,
                                'ProductNo' => '000'.$p, 'SourceCarName' => 'A & B', 'Family' => 'CAB',
                                'CvCode' => '007', 'Classification' => 'NEEDS_REVIEW', 'ReviewReason' => 'CHECK',
                                'SrNumber' => 'SR'.$lane, 'ProductId' => $p + 1,
                                'SrIssueDate' => sprintf('2026-11-%02d', $i + 1),
                                'OriginalQty' => match ($i) {
                                    0 => null, 1 => '0', 2 => '-1.2500', 3 => $p === 5 ? '1234567890123456' : '5',
                                    default => (string) ($p + $i + $id + $lane),
                                },
                                'OriginalCum' => (string) ($i + 3 * $id),
                            ];
                            fwrite($input, json_encode($row, JSON_THROW_ON_ERROR)."\n");
                        }
                    }
                }
            }
        }
        rewind($input);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $start = hrtime(true);
        $write->invoke($generator, $book, $input, $models, $type, $stream);
        $book->setActiveSheetIndex(0);
        $stream?->rememberStyles($book);
        (new Xlsx($book))->save($file);
        $stream?->merge($file, $book);

        return [round((hrtime(true) - $start) / 1e6), $stream?->count() ?? 0, round(memory_get_peak_usage(true) / 1048576, 1)];
    } finally {
        $stream?->clear();
        $book->disconnectWorksheets();
        fclose($input);
    }
}

function weeklyFingerprint(string $file): string
{
    $book = (new Reader)->load($file);
    $hash = hash_init('sha256');
    try {
        foreach ($book->getAllSheets() as $sheet) {
            hash_update($hash, serialize([$sheet->getTitle(), $sheet->getFreezePane(), $sheet->getMergeCells()]));
            foreach ($sheet->getComments() as $address => $comment) {
                hash_update($hash, serialize([$address, $comment->getText()->getPlainText()]));
            }
            $addresses = $sheet->getCoordinates();
            sort($addresses, SORT_STRING);
            foreach ($addresses as $address) {
                $cell = $sheet->getCell($address);
                $style = $book->getCellXfByIndex($cell->getXfIndex());
                hash_update($hash, serialize([$address, $cell->getDataType(), (string) $cell->getValue(), $style->getHashCode()]));
            }
        }

        return hash_final($hash);
    } finally {
        $book->disconnectWorksheets();
    }
}

$directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nora-'.bin2hex(random_bytes(12));
if (! mkdir($directory, 0700)) {
    throw new RuntimeException('Temporary directory unavailable.');
}
$old = $directory.'/normal.xlsx';
$new = $directory.'/stream.xlsx';
try {
    foreach (['ORDER', 'ORDER_VARIANCE'] as $type) {
        [$before, , $oldPeak] = buildWeekly($old, $type, false);
        [$after, $cells, $newPeak] = buildWeekly($new, $type, true);
        if ($cells < 1 || weeklyFingerprint($old) !== weeklyFingerprint($new)) {
            throw new RuntimeException('Weekly workbook mismatch '.$type);
        }
        echo "$type PASS normal=$before ms peak=$oldPeak MiB stream=$after ms peak=$newPeak MiB cells=$cells\n";
    }
} finally {
    foreach ([$old, $new] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    rmdir($directory);
}
