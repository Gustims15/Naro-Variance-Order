<?php

// Offline regression against the renderer captured before Phase 01; no database connection.
use App\Support\Exports\ExcelReportGenerator;
use App\Support\Exports\ExportDataProvider;
use App\Support\Exports\LegacyExcelReportGenerator;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

require dirname(__DIR__).'/vendor/autoload.php';
$directory = dirname(__DIR__).'/storage/app/private/export-benchmark';
$legacy = str_replace('final class ExcelReportGenerator', 'final class LegacyExcelReportGenerator', file_get_contents($directory.'/generator-before.php'));
file_put_contents($directory.'/legacy-renderer.php', $legacy);
require $directory.'/legacy-renderer.php';
$stream = fopen($directory.'/reference.jsonl', 'rb');
$sample = [];
$products = [];
while (($line = fgets($stream)) !== false) {
    $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    $model = $row['CarModelId'];
    $key = $row['ProductNo'];
    $products[$model] ??= [];
    if (count($products[$model]) < 4 || isset($products[$model][$key])) {
        $products[$model][$key] = true;
        $sample[] = (object) $row;
    }
}
fclose($stream);
$results = [];
foreach ([ExcelReportGenerator::ORDER, ExcelReportGenerator::ORDER_VARIANCE] as $type) {
    $snapshots = [];
    foreach ([LegacyExcelReportGenerator::class, ExcelReportGenerator::class] as $class) {
        $renderer = new $class(new ExportDataProvider);
        $spool = tmpfile();
        [$models, $customer] = (new ReflectionMethod($renderer, 'spoolRows'))->invoke($renderer, [$sample], $type, $spool);
        rewind($spool);
        $book = new Spreadsheet;
        $book->removeSheetByIndex(0);
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
        (new ReflectionMethod($renderer, 'write'))->invoke($renderer, $book, $spool, $models, $customer, 'Rekap', $type);
        $snapshot = [];
        foreach ($book->getAllSheets() as $sheet) {
            $cells = [];
            foreach ($sheet->getCellCollection()->getCoordinates() as $address) {
                $cell = $sheet->getCell($address);
                $style = $sheet->getStyle($address);
                if ($cell->getValue() === null && $style->getFill()->getStartColor()->getRGB() !== '9DC3E6') {
                    continue; // Intentionally unallocated blank cells do not change the visible report.
                }
                $cells[$address] = [$cell->getValue(), $cell->getDataType(), $cell->getFormattedValue(),
                    $style->getFont()->getBold(), $style->getFill()->getStartColor()->getRGB(),
                    $style->getAlignment()->getVertical(), $style->getAlignment()->getWrapText()];
            }
            ksort($cells);
            $snapshot[$sheet->getTitle()] = ['cells' => $cells, 'merges' => $sheet->getMergeCells(), 'freeze' => $sheet->getFreezePane(),
                'widths' => array_map(fn ($column) => $column->getWidth(), $sheet->getColumnDimensions())];
        }
        $snapshots[] = $snapshot;
        fclose($spool);
        $book->disconnectWorksheets();
        unset($book);
    }
    if ($snapshots[0] !== $snapshots[1]) {
        foreach ($snapshots[0] as $sheet => $expected) {
            foreach ($expected['cells'] as $cell => $value) {
                if ($value !== ($snapshots[1][$sheet]['cells'][$cell] ?? null)) {
                    echo json_encode(['type' => $type, 'sheet' => $sheet, 'cell' => $cell, 'expected' => $value,
                        'actual' => $snapshots[1][$sheet]['cells'][$cell] ?? null]), PHP_EOL;
                    exit(1);
                }
            }
        }
        throw new RuntimeException('Worksheet structure changed.');
    }
    $results[$type] = 'PASS';
}
echo json_encode(['sample_records' => count($sample), 'products' => array_sum(array_map(count(...), $products)), 'results' => $results]), PHP_EOL;
