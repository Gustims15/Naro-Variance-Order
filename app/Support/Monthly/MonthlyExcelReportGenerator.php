<?php

namespace App\Support\Monthly;

use App\Models\User;
use App\Support\Exports\ExcelReportNumbers;
use App\Support\Exports\ExportRejected;
use App\Support\Exports\HistoricalOrderHighlight;
use App\Support\Exports\WeeklyQuantityStream;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Settings;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

final class MonthlyExcelReportGenerator
{
    private const string QUANTITY_FORMAT = '#,##0.###;[Red]-#,##0.###;0';

    private const string PERCENTAGE_FORMAT = '0%;[Red]-0%;0%';

    private const string DIFF_QUANTITY_FORMAT = '#,##0;[Red]-#,##0;0';

    private array $styleIndexes = [];

    private array $excelDates = [];

    private int $memoryLimit = 0;

    private int $writtenRows = 0;

    private string $metadataColumn;

    private ?WeeklyQuantityStream $quantities = null;

    private array $quantityStyles = [];

    private array $diffStyles = [];

    private array $blankStyles = [];

    private ?int $identityStyleIndex = null;

    private int $mergedRows = 0;

    private int $diffStreamRows = 0;

    private ?int $snapshotStyle = null;

    private int $sheetNo = 0;

    public function __construct(private readonly MonthlyReportDataProvider $provider) {}

    public function generate(User $actor, array $filters, ?callable $progress = null): array
    {
        $this->memoryLimit = ini_parse_quantity((string) ini_get('memory_limit'));
        $this->styleIndexes = $this->excelDates = [];
        $this->writtenRows = $this->diffStreamRows = $this->mergedRows = 0;

        $aggregateStarted = hrtime(true);
        $data = $this->provider->aggregate($actor, $filters);
        $detailCount = count($data['monthly_order_details']);
        $unknownCount = count($data['data_validation']['unassigned_order_details'] ?? []);
        gc_collect_cycles();
        gc_mem_caches();
        $this->logMemory('aggregate', $detailCount, $unknownCount, $aggregateStarted);
        if ($progress !== null) {
            $progress(1);
        }
        $this->memoryGuard();

        $directory = storage_path('app/private/exports');
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create private Monthly Report directory.');
        }

        $temporary = null;
        $cellCacheDirectory = null;
        $previousCellCache = Settings::getCache();
        $cellCache = null;
        $book = null;
        $writer = null;
        try {
            $temporary = $this->temporaryPath($directory);
            $cellCacheDirectory = $directory.DIRECTORY_SEPARATOR.'.monthly-cells-'.bin2hex(random_bytes(16));
            if (! mkdir($cellCacheDirectory, 0700) && ! is_dir($cellCacheDirectory)) {
                throw new RuntimeException('Could not create private Monthly cell cache.');
            }
            $cellCache = new MonthlySpreadsheetCellCache($cellCacheDirectory.DIRECTORY_SEPARATOR.'cells.cache', bufferLimit: 8 * 1024 * 1024, compactOffsets: true);
            Settings::setCache($cellCache);

            $book = new Spreadsheet;
            $book->removeSheetByIndex(0);
            $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
            $book->getProperties()->setCreator('NORA-PPC')->setTitle('Monthly Report');

            $writeStarted = hrtime(true);
            $this->quantities = $detailCount >= 5000 ? new WeeklyQuantityStream($directory) : null;
            $this->writeMonthlyWorkbook($book, $data);
            if ($data['monthly_order_details'] !== []) {
                throw new RuntimeException('Monthly Report contains unconsumed order details.');
            }
            unset($data);
            gc_collect_cycles();
            gc_mem_caches();
            $book->setActiveSheetIndex(0);
            $this->logMemory('cells_written', $detailCount, $unknownCount, $writeStarted, $cellCache);
            if ($progress !== null) {
                $progress(2);
            }
            $cellCache->releaseIfLowMemory();
            $this->memoryGuard();

            $saveStarted = hrtime(true);
            $cellCache->beginSequentialSave();
            $writer = new Xlsx($book);
            $writer->setPreCalculateFormulas(false);
            $writer->setUseDiskCaching(true, $cellCacheDirectory);
            $this->quantities?->rememberStyles($book);
            $writer->save($temporary);
            $this->quantities?->merge($temporary, $book);
            $this->logMemory('xlsx_saved', $detailCount, $unknownCount, $saveStarted, $cellCache);
            if ($progress !== null) {
                $progress(3);
            }

            $size = filesize($temporary);
            if ($size === false || $size < 1) {
                throw new RuntimeException('Monthly Report workbook was not written.');
            }

            $name = 'monthly-'.bin2hex(random_bytes(16)).'.xlsx';
            $destination = $directory.DIRECTORY_SEPARATOR.$name;
            if (! rename($temporary, $destination)) {
                throw new RuntimeException('Could not publish Monthly Report workbook.');
            }

            return [
                'FilePath' => 'exports/'.$name,
                'FileName' => $name,
                'FileSize' => $size,
                'ReportType' => 'MONTHLY',
            ];
        } finally {
            $this->quantities?->clear();
            $this->quantities = null;
            $this->quantityStyles = $this->diffStyles = $this->blankStyles = [];
            $this->identityStyleIndex = null;
            $this->snapshotStyle = null;
            unset($writer);
            $book?->disconnectWorksheets();
            unset($book);
            gc_collect_cycles();
            if ($cellCache !== null) {
                Settings::setCache($previousCellCache);
                if (! $cellCache->clear()) {
                    throw new RuntimeException('Could not clear private Monthly cell cache.');
                }
            }
            if ($cellCacheDirectory !== null && is_dir($cellCacheDirectory) && ! rmdir($cellCacheDirectory)) {
                throw new RuntimeException('Could not remove private Monthly cell cache.');
            }
            if ($temporary !== null && is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function writeMonthlyWorkbook(Spreadsheet $book, array &$data): void
    {
        $models = [];
        $snapshots = [];
        foreach ($data['snapshots'] as $snapshot) {
            $scope = $snapshot['customer_id'].':'.$snapshot['model_type_id'];
            $models[$scope] ??= ['name' => $snapshot['model_type'], 'carmaker' => $snapshot['customer_name'], 'months' => [], 'unknown' => []];
            $snapshots[$scope][$snapshot['snapshot_version_id']] = $snapshot;
        }
        foreach ($data['monthly_summary'] as $summary) {
            $scope = $summary['customer_id'].':'.$summary['model_type_id'];
            $month = sprintf('%04d-%02d', $summary['year'], $summary['month']);
            $models[$scope]['months'][$month]['summary'] = $summary;
            $totals = $summary['snapshot_totals'] ?? [];
            [, $latestKey] = MonthlyReportComparison::latestPair($totals);
            $models[$scope]['months'][$month]['sr_source'] = $latestKey === null
                ? null
                : $totals[$latestKey];
        }
        foreach ($data['monthly_order_details'] as $index => $detail) {
            $scope = $detail[0].':'.$detail[2];
            $month = sprintf('%04d-%02d', $detail[6], $detail[7]);
            $period = $this->periodKey($detail[8], $detail[14], $detail[15]);
            $models[$scope]['months'][$month]['columns'][$period] = [$detail[8], $detail[14], $detail[15]];
            $models[$scope]['months'][$month]['products']['p:'.$detail[9]]['rows'][$detail[4]][] = $index;

            $sourceVersion = $models[$scope]['months'][$month]['sr_source']['snapshot_version_id'] ?? null;
            if ($detail[14] !== null && $sourceVersion !== null && (int) $detail[4] === (int) $sourceVersion) {
                $srTotal = &$models[$scope]['months'][$month]['sr_totals'][$detail[14]];
                if ($detail[16] === null) {
                    $srTotal['has_missing'] = true;
                } else {
                    $srTotal['qty'] = MonthlyDecimal::add($srTotal['qty'] ?? '0', $detail[16]);
                }
                unset($srTotal);
            }
        }
        foreach ($data['monthly_variance_analysis'] as $change) {
            $scope = $change['customer_id'].':'.$change['model_type_id'];
            $month = sprintf('%04d-%02d', $change['year'], $change['month']);
            $models[$scope]['months'][$month]['products']['p:'.$change['product_no']]['change'] = $change;
        }
        foreach ($data['data_validation']['unassigned_order_details'] ?? [] as $index => $detail) {
            if ($this->matchesDetailFilters($detail, $data['filters'])) {
                $scope = $detail['customer_id'].':'.$detail['model_type_id'];
                $models[$scope]['unknown'][] = $index;
            }
        }
        if ($models === []) {
            throw new ExportRejected('No Monthly Report data matches the filters.');
        }
        $used = [];
        unset($data['monthly_variance_analysis'], $data['monthly_summary'], $data['snapshots'], $detail, $summary, $change);
        foreach (array_keys($models) as $scope) {
            $model = $models[$scope];
            unset($models[$scope]);
            if ($model['months'] === [] && $model['unknown'] === []) {
                continue;
            }
            $sheet = $book->createSheet();
            $this->sheetNo = $book->getSheetCount();
            $this->quantityStyles = $this->diffStyles = $this->blankStyles = [];
            $this->identityStyleIndex = null;
            $this->snapshotStyle = null;
            $sheet->setTitle($this->uniqueTitle((string) $model['name'], $used));
            $sheet->getSheetView()->setZoomScale(90);
            $sheet->setShowGridlines(false);
            $sheet->getDefaultRowDimension()->setRowHeight(19);
            $sheet->getColumnDimension('F')->setVisible(false);
            $lastDataColumn = 15;
            foreach ($model['months'] as $section) {
                $lastDataColumn = max($lastDataColumn, 8 + count($section['columns'] ?? []));
            }
            if ($lastDataColumn + 3 > 16384) {
                throw new ExportRejected('Monthly Report exceeds Excel column capacity for summary and audit metadata.');
            }
            $this->metadataColumn = Coordinate::stringFromColumnIndex($lastDataColumn + 1);
            $sheet->getColumnDimension($this->metadataColumn)->setVisible(false);
            $this->writeText($sheet, $this->metadataColumn.'1', 'Audit metadata');

            $this->setWidths($sheet, ['A' => 15, 'B' => 19, 'C' => 12, 'D' => 14, 'E' => 17, 'F' => 24, 'G' => 25]);
            $this->writeText($sheet, 'A1', 'MONTHLY ORDER VARIANCE REPORT');
            $sheet->mergeCells('A1:G1');
            $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(18);
            $sheet->getRowDimension(1)->setRowHeight(32);
            $this->writeText($sheet, 'A2', 'CarMaker: '.$model['carmaker'].' — CarLane: '.$model['name']);
            $sheet->mergeCells('A2:G2');
            $sheet->mergeCells('A3:G3');
            ksort($model['months']);
            $monthLabels = array_map(fn (string $month): string => $this->monthLabel($month), array_keys($model['months']));
            $this->writeText($sheet, 'A3', 'Periode: '.($monthLabels === [] ? 'Belum teridentifikasi' : implode(' / ', $monthLabels)));
            $sheet->getStyle('A2:A3')->getFont()->setSize(12)->getColor()->setRGB('444444');
            $sheet->getRowDimension(2)->setRowHeight(23);
            $sheet->getRowDimension(3)->setRowHeight(23);
            $row = 4;
            $freeze = null;
            unset($section);
            foreach (array_keys($model['months']) as $month) {
                $section = $model['months'][$month];
                $this->writeMonth(
                    $sheet, $row, $month, $section, $snapshots[$scope], $data['monthly_order_details'], $freeze,
                    $data['product_import_order'][$scope.':'.$month] ?? [],
                );
                unset($section, $model['months'][$month]['products'], $model['months'][$month]['summary'],
                    $data['product_import_order'][$scope.':'.$month]);
            }
            if ($model['unknown'] !== []) {
                $sheet->getColumnDimension('F')->setVisible(true);
                $this->writeUnknown($sheet, $row, $model['unknown'], $data['data_validation']['unassigned_order_details']);
            }
            $this->writeMonthlySummary($sheet, $model['months'], $lastDataColumn + 2);
            if ($freeze !== null) {
                $sheet->freezePane($freeze);
            }
            unset($model);
            $this->memoryGuard();
        }
        if ($book->getSheetCount() === 0) {
            throw new ExportRejected('No Monthly Report detail matches the filters.');
        }
    }

    private function writeMonthlySummary(Worksheet $sheet, array $months, int $startColumn): void
    {
        if ($months === []) {
            return;
        }
        $labelColumn = Coordinate::stringFromColumnIndex($startColumn);
        $valueColumn = Coordinate::stringFromColumnIndex($startColumn + 1);
        $this->setWidths($sheet, [$labelColumn => 27, $valueColumn => 23]);

        $row = 5;
        foreach ($months as $month => $section) {
            $source = $section['sr_source'] ?? null;
            $srTotals = $section['sr_totals'] ?? [];
            $dates = [];
            foreach ($section['columns'] ?? [] as $period) {
                if ($period[1] !== null) {
                    $dates[$period[1]] = true;
                }
            }
            $dates = array_keys($dates);
            sort($dates, SORT_STRING);

            $dateCount = count($dates);
            $previousDate = $dates[$dateCount - 2] ?? null;
            $latestDate = $dates[$dateCount - 1] ?? null;
            $initial = $previousDate === null ? null : ($srTotals[$previousDate]['qty'] ?? null);
            $latest = $latestDate === null ? null : ($srTotals[$latestDate]['qty'] ?? null);
            $delta = $initial !== null && $latest !== null
                ? MonthlyDecimal::subtract($latest, $initial)
                : null;
            $percentage = $delta === null ? null : MonthlyDecimal::percentage($delta, $initial);

            $this->assertRow($row + count($dates) + 12);
            $titleRange = $labelColumn.$row.':'.$valueColumn.$row;
            $sheet->mergeCells($titleRange);
            $this->writeText($sheet, $labelColumn.$row, 'SUMMARY - '.$this->monthLabel($month));
            $sheet->getStyle($titleRange)->applyFromArray([
                'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => '24476A']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DDEBF7']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
            ]);
            $row++;
            $headerRow = $row;
            $this->writeText($sheet, $labelColumn.$row, 'SR ISSUE DATE');
            $this->writeText($sheet, $valueColumn.$row, 'QTY SR');
            $this->styleSummaryHeader($sheet, $labelColumn.$row.':'.$valueColumn.$row);
            $this->writeAuditMetadata($sheet, $labelColumn.$row, 'SR ISSUE DATE menggunakan tanggal periode order pada Time Chart.');
            $this->writeAuditMetadata($sheet, $valueColumn.$row,
                'SUM OriginalQty per SR sesuai filter | Snapshot sumber: '.($source['snapshot_date'] ?? '-')
                .' (#'.($source['snapshot_version_id'] ?? '-').') | Tidak mengambil Qty dari snapshot lama.');
            $row++;
            $firstDataRow = $row;

            $incomplete = false;
            foreach ($dates as $srDate) {
                $srTotal = $srTotals[$srDate] ?? [];
                $qty = $srTotal['qty'] ?? null;
                $partial = $qty === null
                    || ($srTotal['has_missing'] ?? false)
                    || ($source['coverage_status'] ?? null) !== 'VERIFIED_COMPLETE';
                if ($partial) {
                    $this->writeText($sheet, $labelColumn.$row, (new DateTimeImmutable($srDate))->format('d/m/Y').' *');
                    $incomplete = true;
                } else {
                    $this->writeDate($sheet, $labelColumn.$row, $srDate);
                }
                $this->writeSummaryValue($sheet, $valueColumn.$row, $qty);
                if ($srDate === $latestDate) {
                    $sheet->getStyle($labelColumn.$row.':'.$valueColumn.$row)->applyFromArray([
                        'font' => ['bold' => true],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EAF1F8']],
                    ]);
                }
                $row++;
            }
            if ($dates === []) {
                $this->writeText($sheet, $labelColumn.$row++, 'Tidak ada SR');
            }

            $sheet->getStyle($labelColumn.$row.':'.$valueColumn.$row)->getBorders()
                ->getTop()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB('819BB1');
            $this->writeAuditMetadata($sheet, $labelColumn.$row,
                'Perbandingan Qty dua SR terakhir pada snapshot yang sama: '.($previousDate ?? '-').' → '.($latestDate ?? '-')
                .' | Tidak melompati SR tanpa Qty.');
            foreach ([
                ['Qty Sebelumnya', $initial, false],
                ['Qty Terakhir', $latest, false],
                ['Diff QTY', $delta, false],
                ['Diff %', $percentage, true],
            ] as [$label, $value, $isPercentage]) {
                $this->writeText($sheet, $labelColumn.$row, $label);
                if ($label === 'Diff QTY') {
                    $this->writeDiffQty($sheet, $valueColumn.$row, $value);
                } else {
                    $this->writeSummaryValue($sheet, $valueColumn.$row, $value, $isPercentage);
                }
                if ($label === 'Diff QTY' || $isPercentage) {
                    $sheet->getStyle($labelColumn.$row.':'.$valueColumn.$row)->applyFromArray([
                        'font' => ['bold' => true],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E7E6E6']],
                    ]);
                }
                $row++;
            }
            $lastDataRow = $row - 1;
            $height = 22.0;
            for ($r = $firstDataRow; $r <= $lastDataRow; $r++) {
                $height = max($height, $sheet->getRowDimension($r)->getRowHeight());
            }
            for ($r = $firstDataRow; $r <= $lastDataRow; $r++) {
                $sheet->getRowDimension($r)->setRowHeight($height);
            }
            $sheet->getStyle($labelColumn.$headerRow.':'.$labelColumn.$lastDataRow)->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_LEFT)->setVertical(Alignment::VERTICAL_CENTER)->setIndent(1);
            $sheet->getStyle($valueColumn.$headerRow.':'.$valueColumn.$lastDataRow)->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_RIGHT)->setVertical(Alignment::VERTICAL_CENTER)->setIndent(1);
            $sheet->getStyle($labelColumn.$firstDataRow.':'.$valueColumn.$lastDataRow)->getFont()->setSize(11);

            if ($incomplete) {
                $noteRange = $labelColumn.$row.':'.$valueColumn.$row;
                $sheet->mergeCells($noteRange);
                $this->writeAuditMetadata($sheet, $labelColumn.$row, '* Qty tidak tersedia atau cakupan snapshot belum terverifikasi.');
                $sheet->getStyle($noteRange)->getFont()->setSize(9)->getColor()->setRGB('666666');
                $sheet->getStyle($noteRange)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setIndent(1);
                $row++;
            }
            $row++;
        }
    }

    private function styleSummaryHeader(Worksheet $sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DDEBF7']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'A6B6C5']]],
        ]);
    }

    private function writeSummaryValue(Worksheet $sheet, string $address, ?string $value, bool $percentage = false): void
    {
        if ($value === null) {
            $this->writeText($sheet, $address, 'N/A');
        } elseif ($percentage) {
            $this->writePercentage($sheet, $address, $value);
        } else {
            $this->writeNumber($sheet, $address, $value);
        }
    }

    private function periodKey(mixed $week, mixed $sr, mixed $etd): string
    {
        return json_encode([$week, $sr, $etd], JSON_THROW_ON_ERROR);
    }

    private function uniqueTitle(string $name, array &$used): string
    {
        $name = trim(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $name), " '\t\r\n");
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
        $base = rtrim(mb_substr($name === '' ? 'Model' : $name, 0, 31), "'");
        $title = $base;
        for ($i = 2; isset($used[mb_strtolower($title)]); $i++) {
            $suffix = '-'.$i;
            $title = mb_substr($base, 0, 31 - strlen($suffix)).$suffix;
        }
        $used[mb_strtolower($title)] = true;

        return $title;
    }

    private function writeMonth(Worksheet $sheet, int &$row, string $month, array $section, array $snapshots, array &$details, ?string &$freeze, array $importOrder): void
    {
        $summary = $section['summary'] ?? [];
        $periods = $section['columns'] ?? [];
        uasort($periods, static fn (array $a, array $b): int => [$a[2], $a[1], $a[0]] <=> [$b[2], $b[1], $b[0]]);
        $columns = [];
        $index = 8;
        if (count($periods) + 8 > 16384) {
            throw new ExportRejected('Monthly Report exceeds Excel column capacity.');
        }
        $totalColumn = Coordinate::stringFromColumnIndex(8 + count($periods));
        $this->assertRow($row + 5);

        $baseline = $summary['baseline_snapshot_version_id'] ?? null;
        $latest = $summary['latest_snapshot_version_id'] ?? null;
        $before = $baseline === null ? '-' : (($snapshots[$baseline]['snapshot_date'] ?? '-').' (#'.$baseline.')');
        $after = $latest === null ? '-' : (($snapshots[$latest]['snapshot_date'] ?? '-').' (#'.$latest.')');
        $sheet->mergeCells('A'.$row.':E'.$row);
        $this->writeText($sheet, 'A'.$row, $this->monthLabel($month).' | '.($summary['coverage_status'] ?? 'UNVERIFIED'));
        $sheet->getStyle('A'.$row)->getFont()->setSize(10)->getColor()->setRGB('666666');
        $this->writeText($sheet, 'F'.$row, 'Pembanding: '.$before.' → '.$after.' | Cakupan: '.($summary['coverage_status'] ?? 'UNVERIFIED').' | Catatan: '.$this->joinValues($summary['coverage_reasons'] ?? []));
        $this->writeText($sheet, 'G'.$row, 'TIME CHART WEEK');
        $this->writeText($sheet, 'G'.($row + 1), 'SR ISSUE DATE');
        $this->writeText($sheet, 'G'.($row + 2), 'ETD PORT');
        foreach ($periods as $key => [$week, $sr, $etd]) {
            $col = Coordinate::stringFromColumnIndex($index++);
            $columns[$key] = $col;
            $sheet->getColumnDimension($col)->setWidth(18);
            $this->writeText($sheet, $col.$row, $week === null ? 'N/A' : 'W'.$week);
            if ($sr !== null) {
                $this->writeDate($sheet, $col.($row + 1), $sr);
            }
            if ($etd !== null) {
                $this->writeDate($sheet, $col.($row + 2), $etd);
            }
        }
        $header = $row + 2;
        foreach (['A' => 'CARNAME', 'B' => 'Prod no', 'C' => 'CV', 'D' => 'FAMILY', 'E' => 'Snapshot Date', 'F' => 'Snapshot ID', 'G' => 'Item'] as $col => $label) {
            $this->writeText($sheet, $col.$header, $label);
        }
        $this->writeText($sheet, $totalColumn.$header, 'Total Qty Bulanan');
        $sheet->getColumnDimension($totalColumn)->setWidth(25);
        $sheet->getStyle('A'.$header.':'.$totalColumn.$header)->applyFromArray(['font' => ['bold' => true], 'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DDEBF7']], 'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'A6B6C5']]]]);
        $sheet->getStyle('G'.$row.':'.$totalColumn.$header)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension($header)->setRowHeight(25);
        if ($columns !== []) {
            $sheet->getStyle('H'.$header.':'.end($columns).$header)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F8CBAD');
        }
        $sheet->getStyle($totalColumn.$header)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('DDEBF7');
        $row = $header + 1;
        $freeze ??= 'H'.$row;
        $timeline = MonthlyReportComparison::timeline($summary['source_snapshots'] ?? [], $snapshots);
        $periodPairs = MonthlyReportComparison::periodPairs($periods, $timeline);
        foreach ($periodPairs as $key => [$previousVersion, $currentVersion]) {
            $previousDate = $timeline[$previousVersion ?? -1]['snapshot_date'] ?? '-';
            $currentDate = $timeline[$currentVersion ?? -1]['snapshot_date'] ?? '-';
            $this->writeAuditMetadata($sheet, $columns[$key].$header, 'Diff periode: '.$previousDate.' → '.$currentDate);
        }
        $products = $section['products'] ?? [];
        MonthlyProductOrder::sort($products, $importOrder);
        foreach ($products as $productKey => $product) {
            $this->writeProduct($sheet, $row, substr($productKey, 2), $product, $columns, $totalColumn, $snapshots, $details, ($summary['comparison_available'] ?? false) ? $baseline : null, ($summary['comparison_available'] ?? false) ? $latest : null, $periodPairs, $timeline);
        }
        $row += 2;
    }

    private function writeProduct(Worksheet $sheet, int &$row, string $productNo, array $product, array $columns, string $totalColumn, array $snapshots, array &$details, ?int $baseline, ?int $latest, array $periodPairs, array $timeline): void
    {
        $versions = $product['rows'] ?? [];
        uksort($versions, static fn ($a, $b): int => [$snapshots[$a]['snapshot_date'] ?? '', (int) $a] <=> [$snapshots[$b]['snapshot_date'] ?? '', (int) $b]);
        $change = $product['change'] ?? [];
        $identityRuns = [];
        $fastMerge = $this->quantities !== null && defined(Worksheet::class.'::MERGE_CELL_CONTENT_HIDE');
        $varianceState = [];
        $previousPeriods = [];
        foreach ($versions as $version => $indexes) {
            $lanes = [];
            $occurrences = [];
            $currentPeriods = [];
            $total = '0';
            $validTotal = true;
            foreach ($indexes as $i) {
                $d = $details[$i];
                $key = $this->periodKey($d[8], $d[14], $d[15]);
                HistoricalOrderHighlight::record($currentPeriods, $key, $d[14], $d[16], $d[17]);
                $identity = json_encode([$d[10], $d[12], $d[13], $d[20]], JSON_THROW_ON_ERROR);
                $lane = $occurrences[$identity][$key] ?? 0;
                $occurrences[$identity][$key] = $lane + 1;
                $lanes[$identity][$lane][$key] = $i;
                if ($d[16] === null) {
                    $validTotal = false;
                } else {
                    $total = MonthlyDecimal::add($total, $d[16]);
                }
                MonthlyReportComparison::record($varianceState, $key, $d, $periodPairs, $timeline);
            }
            $first = true;
            foreach ($lanes as $groups) {
                foreach ($groups as $cells) {
                    $this->assertRow($row + 1);
                    $d = $details[reset($cells)];
                    $identity = ['A' => $d[20], 'B' => $productNo, 'C' => $d[12], 'D' => $d[10]];
                    $continuations = [];
                    foreach ($identity as $col => $value) {
                        $last = count($identityRuns[$col] ?? []) - 1;
                        $merge = $value !== null && ($col !== 'C' || $d[13] === 'STRICT');
                        if ($merge && $last >= 0 && $identityRuns[$col][$last]['mergeable']
                            && $identityRuns[$col][$last]['value'] === $value && $identityRuns[$col][$last]['end'] === $row - 1) {
                            $identityRuns[$col][$last]['end'] = $row + 1;
                            if ($fastMerge && (string) $value !== 'N/A') {
                                $continuations[$col] = true;
                            }
                        } else {
                            $identityRuns[$col][] = ['value' => $value, 'start' => $row, 'end' => $row + 1, 'mergeable' => $merge];
                        }
                    }
                    $identityStyle = ['alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER]];
                    $prefix = '';
                    $streamSnapshot = $this->quantities !== null && $this->snapshotStyle !== null
                        && $d[5] !== null && is_int($version) && $version > 0;
                    if ($streamSnapshot && count($continuations) === 4 && $this->identityStyleIndex !== null) {
                        foreach ($continuations as $col => $_) {
                            $prefix .= '<c r="'.$col.$row.'" s="'.$this->identityStyleIndex.'"/>';
                        }
                        $this->mergedRows++;
                    } else {
                        foreach ($identity as $col => $value) {
                            if ($value !== null && ! isset($continuations[$col])) {
                                $this->writeText($sheet, $col.$row, (string) $value);
                            }
                            $this->styleCell($sheet, $col.$row, 'identity', $identityStyle);
                            if ($fastMerge && $this->identityStyleIndex === null && $value !== null && (string) $value !== 'N/A') {
                                $this->identityStyleIndex = $sheet->getCell($col.$row)->getXfIndex();
                                $this->quantities->useStyle($this->identityStyleIndex);
                            }
                        }
                    }
                    if ($streamSnapshot) {
                        $serial = $this->excelDates[$d[5]] ??= Date::PHPToExcel(new DateTimeImmutable($d[5], new DateTimeZone('UTC')));
                        $prefix .= '<c r="E'.$row.'" s="'.$this->snapshotStyle.'" t="n"><v>'.$serial.'</v></c>'
                            .'<c r="F'.$row.'" t="inlineStr"><is><t>'.$version.'</t></is></c>';
                    } else {
                        if ($d[5] !== null) {
                            $this->writeDate($sheet, 'E'.$row, $d[5]);
                        }
                        $this->styleCell($sheet, 'E'.$row, 'identity', $identityStyle);
                        $this->writeText($sheet, 'F'.$row, (string) $version);
                        if ($this->quantities !== null && $d[5] !== null && $this->snapshotStyle === null) {
                            $this->snapshotStyle = $sheet->getCell('E'.$row)->getXfIndex();
                            $this->quantities->useStyle($this->snapshotStyle);
                        }
                    }
                    $this->writeText($sheet, 'G'.$row, 'Qty');
                    $this->writeText($sheet, 'G'.($row + 1), 'Cum');
                    if ($d[13] !== 'STRICT') {
                        $this->writeAuditMetadata($sheet, 'C'.$row, $d[13]);
                    }
                    $pending = [];
                    $actual = $snapshots[$version]['actual_until_date'] ?? null;
                    foreach ($cells as $key => $i) {
                        $v = $details[$i];
                        $col = $columns[$key];
                        $color = HistoricalOrderHighlight::baseFill($v[14], $actual);
                        $previous = HistoricalOrderHighlight::previous($currentPeriods, $previousPeriods, $key, $v[14], $actual);
                        foreach ([0 => 16, 1 => 17] as $offset => $field) {
                            if ($v[$field] !== null) {
                                $changed = HistoricalOrderHighlight::changed($v[$field], $previous[$offset]);
                                $fill = $changed ? HistoricalOrderHighlight::REVISED_FILL : $color;
                                if ($this->quantities === null) {
                                    $this->writeNumber($sheet, $col.($row + $offset), $v[$field], black: $changed, fill: $fill);
                                } else {
                                    $pending[$offset][$col] = [$v[$field], $changed, $fill];
                                }
                            }
                        }
                        if (! in_array($v[19], ['BASELINE', 'COMPARABLE', 'NO_COMPARATOR'], true) || ($v[16] === null && $v[17] === null)) {
                            $this->writeAuditMetadata($sheet, $col.$row, $v[19].(($v[16] === null && $v[17] === null) ? ' | Qty dan Cum NULL (record tersedia)' : ''));
                        }
                    }
                    if (isset($pending[0]) || $prefix !== '') {
                        $this->quantityRow($sheet, $row, $pending[0] ?? [], $prefix);
                    }
                    if (isset($pending[1])) {
                        $this->quantityRow($sheet, $row + 1, $pending[1]);
                    }
                    if ($first) {
                        $value = $validTotal ? $total : null;
                        if ($baseline !== null && (int) $version === $baseline) {
                            $value = $change['initial_qty'] ?? null;
                        }
                        if ($latest !== null && (int) $version === $latest) {
                            $value = $change['latest_qty'] ?? null;
                        }
                        if ($value !== null) {
                            $this->writeNumber($sheet, $totalColumn.$row, $value);
                        } else {
                            $this->writeText($sheet, $totalColumn.$row, 'N/A');
                        }
                        $this->styleCell($sheet, $totalColumn.$row, 'total', ['font' => ['bold' => true], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EAF1F8']]]);
                        $first = false;
                    }
                    $row += 2;
                    $this->writtenRows += 2;
                    if ($this->writtenRows % 500 === 0) {
                        $this->memoryGuard();
                    }
                }
            }
            $previousPeriods = $currentPeriods;
        }
        foreach ($identityRuns as $col => $runs) {
            foreach ($runs as $run) {
                if ($run['mergeable']) {
                    $range = $col.$run['start'].':'.$col.$run['end'];
                    if ($fastMerge && (string) $run['value'] !== 'N/A') {
                        $sheet->mergeCells($range, Worksheet::MERGE_CELL_CONTENT_HIDE);
                    } else {
                        $sheet->mergeCells($range);
                    }
                }
            }
        }
        $this->assertRow($row + 1);
        if ($versions === []) {
            $this->writeText($sheet, 'B'.$row, $productNo);
        }
        $this->writeText($sheet, 'G'.$row, 'Diff QTY');
        $this->writeText($sheet, 'G'.($row + 1), 'Diff %');
        $comparisons = MonthlyReportComparison::summarize($varianceState, $periodPairs, $timeline);
        $streamDiff = $versions !== [] && $this->streamVariance($row, $columns, $comparisons);
        foreach ($comparisons as $key => $comparison) {
            $col = $columns[$key];
            if (! $streamDiff) {
                $this->writeDiffQty($sheet, $col.$row, $comparison['delta']);
                if ($comparison['percentage'] !== null) {
                    $this->writePercentage($sheet, $col.($row + 1), $comparison['percentage']);
                } else {
                    $this->writeText($sheet, $col.($row + 1), 'N/A');
                }
            }
            if ($comparison['status'] !== 'COMPARABLE') {
                $this->writeAuditMetadata($sheet, $col.$row, $comparison['status']);
            } elseif ($comparison['percentage'] === null) {
                $this->writeAuditMetadata($sheet, $col.($row + 1), 'ZERO_DENOMINATOR');
            }
        }
        $this->writeDiffQty($sheet, $totalColumn.$row, $change['variance_qty'] ?? null);
        if (($change['percentage'] ?? null) !== null) {
            $this->writePercentage($sheet, $totalColumn.($row + 1), $change['percentage']);
        } else {
            $this->writeText($sheet, $totalColumn.($row + 1), 'N/A');
        }
        $status = $change['comparison_status'] ?? 'NO_COMPARATOR';
        if ($status !== 'COMPARABLE') {
            $this->writeAuditMetadata($sheet, 'G'.$row, $status);
        }
        if (($change['period_comparison_status'] ?? null) !== null || ($change['duplicate_product'] ?? false)) {
            $this->writeAuditMetadata($sheet, 'G'.$row, ($change['period_comparison_status'] ?? '').(($change['duplicate_product'] ?? false) ? ' | DUPLICATE PRODUCT' : ''));
        }
        $this->styleVarianceRows($sheet, $row, $totalColumn, $streamDiff);
        if ($this->quantities !== null && $this->blankStyles === [] && $versions !== []) {
            foreach ([0, 1] as $offset) {
                $style = $sheet->getCell('A'.($row + $offset))->getXfIndex();
                $this->blankStyles[$offset] = $style;
                $this->quantities->useStyle($style);
            }
        }
        if (! $streamDiff && $this->quantities !== null && count($this->diffStyles) < 4) {
            foreach ($comparisons as $key => $comparison) {
                foreach (['delta', 'percentage'] as $offset => $field) {
                    $kind = $offset * 2 + (int) ($comparison[$field] === null);
                    if (isset($this->diffStyles[$kind])) {
                        continue;
                    }
                    $cell = $sheet->getCell($columns[$key].($row + $offset));
                    if ($comparison[$field] !== null && $cell->getDataType() !== DataType::TYPE_NUMERIC) {
                        continue;
                    }
                    $this->diffStyles[$kind] = $cell->getXfIndex();
                    $this->quantities->useStyle($this->diffStyles[$kind]);
                }
                if (count($this->diffStyles) === 4) {
                    break;
                }
            }
        }
        $sheet->getRowDimension($row + 2)->setRowHeight(9);
        $row += 3;

        foreach ($versions as $indexes) {
            foreach ($indexes as $i) {
                unset($details[$i]);
            }
        }
    }

    private function streamVariance(int $row, array $columns, array $comparisons): bool
    {
        if ($this->quantities === null || $this->blankStyles === [] || $this->diffStyles === [] || $columns === [] || count($columns) !== count($comparisons)) {
            return false;
        }
        $xml = ['', ''];
        foreach ($columns as $key => $letter) {
            if (! isset($comparisons[$key])) {
                return false;
            }
            foreach (['delta', 'percentage'] as $offset => $field) {
                $value = $comparisons[$key][$field];
                $index = $this->diffStyles[$offset * 2 + (int) ($value === null)] ?? null;
                if ($index === null) {
                    return false;
                }
                if ($value === null) {
                    $body = 't="inlineStr"><is><t>N/A</t></is>';
                } else {
                    $value = $offset === 1 ? $this->percentageFraction($value) : $this->diffValue($value);
                    if (! ExcelReportNumbers::canStream($value)) {
                        return false;
                    }
                    $body = 't="n"><v>'.$value.'</v>';
                }
                $xml[$offset] .= '<c r="'.$letter.($row + $offset).'" s="'.$index.'" '.$body.'</c>';
            }
        }
        foreach ($xml as $offset => $line) {
            $prefix = '';
            foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $col) {
                $prefix .= '<c r="'.$col.($row + $offset).'" s="'.$this->blankStyles[$offset].'"/>';
            }
            $this->quantities->append($this->sheetNo, $row + $offset, $line, count($columns) + 6, $prefix);
        }
        $this->diffStreamRows += 2;

        return true;
    }

    private function styleVarianceRows(Worksheet $sheet, int $row, string $totalColumn, bool $streamDiff): void
    {
        $end = Coordinate::columnIndexFromString($totalColumn);
        $border = ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'A6B6C5']];
        $shading = ['font' => ['bold' => true], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E7E6E6']]];
        $top = ['borders' => ['top' => $border]];
        $bottom = ['borders' => ['bottom' => $border]];
        $topShaded = $shading + $top;
        $bottomShaded = $shading + $bottom;
        for ($index = $streamDiff ? 7 : 1; $index <= $end; $index++) {
            if ($streamDiff && $index === 8) {
                $index = $end;
            }
            $column = Coordinate::stringFromColumnIndex($index);
            $shaded = $index >= 7;
            $this->styleCell($sheet, $column.$row, $shaded ? 'variance-top-shaded' : 'variance-top', $shaded ? $topShaded : $top);
            $this->styleCell($sheet, $column.($row + 1), $shaded ? 'variance-bottom-shaded' : 'variance-bottom', $shaded ? $bottomShaded : $bottom);
        }
    }

    private function writeUnknown(Worksheet $sheet, int &$row, array $indexes, array &$details): void
    {
        $this->assertRow($row + 1);
        $this->writeText($sheet, 'A'.$row++, 'TIME CHART BELUM TERIDENTIFIKASI — tidak termasuk total bulanan');
        foreach (['Product No', 'Family', 'CV', 'Snapshot Date', 'Snapshot ID', 'Week', 'SR ISSUE DATE', 'ETD', 'Qty', 'Cum', 'CV Status', 'Tahun', 'Bulan', 'Validasi', 'CARNAME'] as $i => $label) {
            $this->writeText($sheet, Coordinate::stringFromColumnIndex($i + 1).$row, $label);
        }
        $sheet->getStyle('A'.$row.':O'.$row)->getFont()->setBold(true);
        $row++;
        foreach ($indexes as $i) {
            $this->assertRow($row);
            $d = $details[$i];
            foreach (['A' => 'product_no', 'B' => 'family', 'C' => 'cv', 'E' => 'snapshot_version_id', 'F' => 'time_chart_week', 'K' => 'cv_status', 'L' => 'time_chart_year', 'M' => 'time_chart_month', 'N' => 'validation_status', 'O' => 'source_car_name'] as $col => $field) {
                if ($d[$field] !== null) {
                    $this->writeText($sheet, $col.$row, (string) $d[$field]);
                }
            }
            foreach (['D' => 'snapshot_date', 'G' => 'sr_issue_date', 'H' => 'etd'] as $col => $field) {
                if ($d[$field] !== null) {
                    $this->writeDate($sheet, $col.$row, $d[$field]);
                }
            }
            foreach (['I' => 'qty', 'J' => 'cum'] as $col => $field) {
                if ($d[$field] !== null) {
                    $this->writeNumber($sheet, $col.$row, $d[$field]);
                }
            }
            $row++;
            unset($details[$i], $d);
            if (++$this->writtenRows % 500 === 0) {
                $this->memoryGuard();
            }
        }
    }

    private function writeAuditMetadata(Worksheet $sheet, string $address, string $value): void
    {
        [, $row] = Coordinate::coordinateFromString($address);
        $target = $this->metadataColumn.$row;
        $entry = json_encode(['cell' => $address, 'value' => $value], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $previous = $sheet->getCellCollection()->has($target) ? (string) $sheet->getCell($target)->getValue() : '';
        $this->writeText($sheet, $target, $previous === '' ? $entry : $previous."\n".$entry);
    }

    private function writeText(Worksheet $sheet, string $address, string $value): void
    {
        if (mb_strlen($value) > 32767) {
            throw new ExportRejected('Monthly Report text exceeds Excel cell capacity.');
        }
        $cell = $sheet->getCell($address)->setValueExplicit($value, DataType::TYPE_STRING);
        if ($value === 'N/A') {
            $this->styleCell($sheet, $cell, 'na-right', [
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
            ]);
        }
    }

    private function quantityRow(Worksheet $sheet, int $row, array $cells, string $prefix = ''): void
    {
        $extra = substr_count($prefix, '<c ');
        $xml = [];
        foreach ($cells as $column => [$value, $changed, $fill]) {
            $fraction = (int) preg_match('/\.[0-9]*[1-9]/', $value);
            $style = $this->quantityStyles[$fraction][(int) $changed][$fill ?? ''] ?? null;
            if ($style === null || ! ExcelReportNumbers::canStream($value)) {
                foreach ($cells as $col => [$number, $black, $color]) {
                    $index = $this->writeNumber($sheet, $col.$row, $number, black: $black, fill: $color);
                    $fraction = (int) preg_match('/\.[0-9]*[1-9]/', $number);
                    $this->quantityStyles[$fraction][(int) $black][$color ?? ''] = $index;
                    $this->quantities->useStyle($index);
                }
                if ($prefix !== '') {
                    $this->quantities->append($this->sheetNo, $row, '', $extra, $prefix);
                }

                return;
            }
            $xml[Coordinate::columnIndexFromString($column)] = '<c r="'.$column.$row.'" s="'.$style.'" t="n"><v>'.$value.'</v></c>';
        }
        ksort($xml, SORT_NUMERIC);
        $this->quantities->append($this->sheetNo, $row, implode('', $xml), count($xml) + $extra, $prefix);
    }

    private function writeNumber(Worksheet $sheet, string $address, string $value, ?string $format = null, bool $black = false, ?string $fill = null): int
    {
        $cell = ExcelReportNumbers::write($sheet, $address, $value);
        $format ??= preg_match('/\.[0-9]*[1-9]/', $value) ? self::QUANTITY_FORMAT : '#,##0;[Red]-#,##0;0';
        if ($black) {
            $format = str_replace('[Red]', '', $format);
        }
        $variant = 'number-'.$format;
        $attributes = ['numberFormat' => ['formatCode' => $format]];
        if ($fill !== null) {
            $variant .= '-fill-'.$fill.($black ? '-black' : '');
            $attributes['fill'] = ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $fill]];
            if ($black) {
                $attributes['font'] = ['color' => ['rgb' => '000000']];
            }
        }
        $this->styleCell($sheet, $cell, $variant, $attributes);

        return $cell->getXfIndex();
    }

    private function writeDiffQty(Worksheet $sheet, string $address, ?string $value): void
    {
        if ($value === null) {
            $this->writeText($sheet, $address, 'N/A');

            return;
        }
        $this->writeNumber($sheet, $address, $this->diffValue($value), self::DIFF_QUANTITY_FORMAT);
    }

    private function diffValue(string $value): string
    {
        if (! str_contains($value, '.')) {
            return $value;
        }
        $value = rtrim(rtrim($value, '0'), '.');

        return $value === '' || $value === '-' ? '0' : $value;
    }

    private function writePercentage(Worksheet $sheet, string $address, string $percentage): void
    {
        $fraction = $this->percentageFraction($percentage);
        $significantDigits = strlen(ltrim(str_replace(['-', '.'], '', $fraction), '0'));
        if ($significantDigits > 15) {
            $this->writeText($sheet, $address, $this->roundedPercentageLabel($percentage));
            $this->writeAuditMetadata($sheet, $address, 'Persentase presisi penuh: '.$percentage.'%');
            $this->styleCell($sheet, $address, 'exact-percent-'.(str_starts_with($percentage, '-') ? 'negative' : 'positive'), ['alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT], 'font' => ['color' => ['rgb' => str_starts_with($percentage, '-') ? 'FF0000' : '000000']]]);

            return;
        }

        $this->writeNumber($sheet, $address, $fraction, self::PERCENTAGE_FORMAT);
    }

    private function writeDate(Worksheet $sheet, string $address, string $value): void
    {
        $date = $this->excelDates[$value] ??= Date::PHPToExcel(new DateTimeImmutable($value, new DateTimeZone('UTC')));
        $cell = $sheet->getCell($address)->setValueExplicit($date, DataType::TYPE_NUMERIC);
        $this->styleCell($sheet, $cell, 'date', [
            'numberFormat' => ['formatCode' => 'dd/mm/yyyy'],
        ]);
    }

    private function styleCell(Worksheet $sheet, string|Cell $address, string $variant, array $attributes): void
    {
        $cell = $address instanceof Cell ? $address : $sheet->getCell($address);
        $base = $cell->getXfIndex();
        $key = $base.':'.$variant;
        if (! isset($this->styleIndexes[$key])) {
            $book = $sheet->getParent();
            $style = clone $book->getCellXfByIndex($base);
            $style->applyFromArray($attributes);
            $existing = $book->getCellXfByHashCode($style->getHashCode());
            if ($existing !== false) {
                $style = $existing;
            } else {
                $book->addCellXf($style);
            }
            $this->styleIndexes[$key] = $style->getIndex();
        }
        $cell->setXfIndex($this->styleIndexes[$key]);
    }

    private function setWidths(Worksheet $sheet, array $widths): void
    {
        foreach ($widths as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
    }

    private function matchesDetailFilters(array $detail, array $filters): bool
    {
        if (($filters['families'] ?? []) !== [] && ! in_array($detail['family'], $filters['families'], true)) {
            return false;
        }
        if (($filters['cv_ids'] ?? []) !== []
            && ($detail['cv_status'] !== 'STRICT' || ! in_array((int) $detail['cv_id'], $filters['cv_ids'], true))) {
            return false;
        }

        return true;
    }

    private function joinValues(array $values): string
    {
        return implode('; ', array_map(
            static fn (mixed $value): string => is_scalar($value) ? (string) $value : json_encode($value, JSON_THROW_ON_ERROR),
            $values,
        ));
    }

    private function monthLabel(string $month): string
    {
        $names = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        [$year, $number] = explode('-', $month);

        return ($names[(int) $number] ?? $number).' '.$year;
    }

    private function roundedPercentageLabel(string $percentage): string
    {
        $negative = str_starts_with($percentage, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($percentage, '-')), 2, '');
        $digits = ltrim($whole, '0') ?: '0';
        if ((int) ($fraction[0] ?? '0') >= 5) {
            for ($i = strlen($digits) - 1; $i >= 0; $i--) {
                if ($digits[$i] !== '9') {
                    $digits[$i] = (string) ((int) $digits[$i] + 1);
                    break;
                }
                $digits[$i] = '0';
            }
            if ($i < 0) {
                $digits = '1'.$digits;
            }
        }

        return ($negative && $digits !== '0' ? '-' : '').$digits.'%';
    }

    private function percentageFraction(string $percentage): string
    {
        $negative = str_starts_with($percentage, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($percentage, '-')), 2, '');
        $digits = ltrim($whole.$fraction, '0') ?: '0';
        $scale = strlen($fraction) + 2;
        $digits = str_pad($digits, $scale + 1, '0', STR_PAD_LEFT);
        $whole = substr($digits, 0, -$scale);
        $fraction = rtrim(substr($digits, -$scale), '0');
        $value = ltrim($whole, '0') ?: '0';
        if ($fraction !== '') {
            $value .= '.'.$fraction;
        }

        return $negative && $value !== '0' ? '-'.$value : $value;
    }

    private function assertRow(int $row): void
    {
        if ($row > 1_048_576) {
            throw new ExportRejected('Monthly Report exceeds Excel worksheet capacity; narrow the filters.');
        }
    }

    private function memoryGuard(): void
    {
        $usage = memory_get_usage(true);
        if ($this->memoryLimit >= 0 && $this->memoryLimit - $usage < 64 * 1024 * 1024) {
            gc_collect_cycles();
            gc_mem_caches();
            $usage = memory_get_usage(true);
        }
        if ($this->memoryLimit >= 0 && $this->memoryLimit - $usage < 16 * 1024 * 1024) {
            throw new ExportRejected(sprintf(
                'Monthly Report memory reserve exhausted after %d rows (%d of %d bytes used).',
                $this->writtenRows,
                $usage,
                $this->memoryLimit,
            ));
        }
    }

    private function logMemory(string $stage, int $detailCount, int $unknownCount, int $started, ?MonthlySpreadsheetCellCache $cache = null): void
    {
        Log::info('Monthly Report memory.', [
            'stage' => $stage,
            'monthly_writer' => 'v7',
            'elapsed_ms' => round((hrtime(true) - $started) / 1_000_000, 3),
            'cell_cache' => $cache?->statistics(),
            'detail_count' => $detailCount,
            'unassigned_detail_count' => $unknownCount,
            'written_rows' => $this->writtenRows,
            'streamed_diff_rows' => $this->diffStreamRows,
            'streamed_merged_rows' => $this->mergedRows,
            'streamed_cells' => $this->quantities?->count() ?? 0,
            'peak_mib' => round(memory_get_peak_usage(true) / 1048576, 1),
            'usage_bytes' => memory_get_usage(),
            'allocated_bytes' => memory_get_usage(true),
            'peak_allocated_bytes' => memory_get_peak_usage(true),
            'memory_limit_bytes' => $this->memoryLimit,
        ]);
    }

    private function temporaryPath(string $directory): string
    {
        $path = $directory.DIRECTORY_SEPARATOR.'monthly-'.bin2hex(random_bytes(16)).'.tmp';
        $handle = fopen($path, 'x+b');
        if ($handle === false) {
            throw new RuntimeException('Could not create temporary Monthly Report workbook.');
        }
        fclose($handle);

        return $path;
    }
}
