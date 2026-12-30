<?php

namespace App\Support\Exports;

use App\Models\ExportRequest;
use App\Models\User;
use App\Support\Monthly\MonthlySpreadsheetCellCache;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Log;
use LogicException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Settings;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

final class ExcelReportGenerator
{
    public const string ORDER = 'ORDER';

    public const string ORDER_VARIANCE = 'ORDER_VARIANCE';

    private const string NUMBER_FORMAT = '#,##0.####';

    private const int LARGE_WORKBOOK_CELLS = 200_000;

    private static bool $building = false;

    private array $styleIndexes = [];

    private array $excelDates = [];

    private int $stylingNanoseconds = 0;

    private int $memoryLimit = 0;

    private const array SPOOL_FIELDS = [
        '_product', '_pair', '_column', '_lane', '_isOrder', 'CarModelId', 'SourceCarName', 'ProductNo',
        'CvCode', 'Family', 'SnapshotDate', 'Classification', 'ReviewReason', 'SrNumber',
        'OriginalQty', 'OriginalCum', 'SrIssueDate', 'ActualUntilDate', 'SnapshotVersionId', 'ProductId',
    ];

    private const array SPOOL_VARIANCE_FIELDS = ['ActualVarianceDetailId', 'ActualEtdPort'];

    public function __construct(private readonly ExportDataProvider $provider) {}

    public function generate(User $actor, int $requestId, string $type = self::ORDER, ?callable $progress = null): array
    {
        $requestedType = $type;
        $firstOnly = in_array($type, FirstOccurrence::TYPES, true);
        if ($firstOnly) {
            $type = self::ORDER_VARIANCE;
        }
        if (! in_array($type, [self::ORDER, self::ORDER_VARIANCE], true) || self::$building) {
            throw new LogicException('Select one supported report and generate one carmaker workbook at a time.');
        }
        self::$building = true;
        $originalMemoryLimit = (string) ini_get('memory_limit');
        $this->memoryLimit = ini_parse_quantity($originalMemoryLimit);
        $started = hrtime(true);
        $diagnostics = new ExportPerformanceDiagnostics;
        $this->stylingNanoseconds = 0;
        $durations = [];
        $phase = 'setup';
        $phaseStarted = $started;
        $completed = false;
        $spool = null;
        $spoolPath = $temporary = null;
        $book = $writer = null;
        $cellCache = $previousCellCache = null;
        $cellCacheDirectory = null;
        $cacheStats = null;
        $quantities = null;
        $estimatedCells = 0;
        $spoolBytes = null;
        try {
            $directory = storage_path('app/private/exports');
            if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
                throw new RuntimeException('Could not create private export directory.');
            }
            $spoolPath = $this->temporaryPath($directory, 'rows-');
            if (($spool = fopen($spoolPath, 'w+b')) === false) {
                throw new RuntimeException('Could not create export spool.');
            }
            $phase = 'query_mapping';
            $diagnostics->phase($phase);
            $phaseStarted = hrtime(true);
            [$models, $carmaker] = $this->spool($actor, $requestId, $type, $spool, $firstOnly);
            $spoolBytes = fstat($spool)['size'] ?? null;
            $durations['query_ms'] = $this->provider->queryNanoseconds() / 1_000_000;
            $durations['result_ready_ms'] = $this->provider->resultReadyNanoseconds() / 1_000_000;
            $durations['fetch_cleanup_ms'] = $durations['query_ms'] - $durations['result_ready_ms'];
            $durations['mapping_spool_ms'] = (hrtime(true) - $phaseStarted - $this->provider->queryNanoseconds()) / 1_000_000;
            if ($progress !== null) {
                $progress(1);
            }
            $phase = 'workbook_setup';
            $diagnostics->phase($phase);
            $phaseStarted = hrtime(true);
            $this->capacity($models);
            if (! rewind($spool)) {
                throw new RuntimeException('Could not rewind export spool.');
            }

            foreach ($models as $model) {
                $estimatedCells += $model['rows'] * max(8, 7 + count($model['columns']));
            }
            if (self::useCellCache($estimatedCells, $this->availableMemory())) {
                $cellCacheDirectory = $directory.DIRECTORY_SEPARATOR.'.weekly-cells-'.bin2hex(random_bytes(16));
                if (! mkdir($cellCacheDirectory, 0700) && ! is_dir($cellCacheDirectory)) {
                    throw new RuntimeException('Could not create private Weekly cell cache directory.');
                }
                $previousCellCache = Settings::getCache();
                $cellCache = new MonthlySpreadsheetCellCache($cellCacheDirectory.DIRECTORY_SEPARATOR.'cells.cache', bufferLimit: 8 * 1024 * 1024, compactOffsets: true);
                Settings::setCache($cellCache);
            }
            if ($cellCache !== null || $estimatedCells >= 12000) {
                $quantities = new WeeklyQuantityStream($directory);
            }
            $book = new Spreadsheet;
            $book->removeSheetByIndex(0);
            $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
            $title = $type === self::ORDER ? 'Rekap Order' : 'Rekap Order + Variance';
            if ($firstOnly) {
                $title = $requestedType === 'NEW_PRODUCT' ? 'New Product' : 'New Order';
            }
            $book->getProperties()->setCreator('NORA-PPC')->setTitle($title);
            $phase = 'cell_writing_styling';
            $diagnostics->phase($phase);
            $phaseStarted = hrtime(true);
            if ($firstOnly && $models === []) {
                $sheet = $book->createSheet();
                $sheet->setTitle($title);
                $sheet->setCellValue('A1', $title);
                $sheet->setCellValue('A2', 'Tidak ada produk yang memenuhi kriteria pada periode dan filter ini.');
                $sheet->getColumnDimension('A')->setWidth(80);
            } else {
                $this->write($book, $spool, $models, $firstOnly ? self::ORDER : $type, $quantities, ! $firstOnly);
            }
            $durations['cell_writing_ms'] = (hrtime(true) - $phaseStarted - $this->stylingNanoseconds) / 1_000_000;
            $durations['styling_merge_ms'] = $this->stylingNanoseconds / 1_000_000;
            if ($progress !== null) {
                $progress(2);
            }
            $diagnostics->phase('writer_setup');
            $book->setActiveSheetIndex(0);
            unset($models, $model);
            $this->styleIndexes = $this->excelDates = [];
            fclose($spool);
            $spool = null;
            gc_collect_cycles();
            gc_mem_caches();
            $cellCache?->beginSequentialSave();
            $this->memoryGuard();
            $temporary = $this->temporaryPath($directory, 'xlsx-');
            $writer = new Xlsx($book);
            $writer->setPreCalculateFormulas(false);
            if ($cellCache !== null) {
                $writer->setUseDiskCaching(true, $cellCacheDirectory);
            }
            $phase = 'save_xlsx';
            $diagnostics->phase($phase);
            $phaseStarted = hrtime(true);
            $quantities?->rememberStyles($book);
            $writer->save($temporary);
            if ($quantities !== null) {
                $mergeStarted = hrtime(true);
                $quantities->merge($temporary, $book);
                $durations['quantity_merge_ms'] = (hrtime(true) - $mergeStarted) / 1_000_000;
            }
            $durations['save_xlsx_ms'] = (hrtime(true) - $phaseStarted) / 1_000_000;
            if ($progress !== null) {
                $progress(3);
            }
            $phase = 'file_publication';
            $diagnostics->phase($phase);
            $phaseStarted = hrtime(true);
            $size = filesize($temporary);
            if ($size === false || $size < 1) {
                throw new RuntimeException('Workbook was not written.');
            }
            $name = 'carmaker-'.$carmaker['id'].'-'.bin2hex(random_bytes(16)).'.xlsx';
            if (! rename($temporary, $directory.DIRECTORY_SEPARATOR.$name)) {
                throw new RuntimeException('Could not finalize workbook.');
            }

            $completed = true;

            return ['FilePath' => 'exports/'.$name, 'FileName' => $name, 'FileSize' => $size, 'ReportType' => $requestedType];
        } finally {
            $diagnostics->phase('cleanup');
            self::$building = false;
            $quantities?->clear();
            $cacheStats = $cellCache?->statistics();
            unset($writer);
            $book?->disconnectWorksheets();
            unset($book);
            if ($cellCache !== null) {
                Settings::setCache($previousCellCache);
                if (! $cellCache->clear()) {
                    Log::warning('Weekly export cell cache cleanup deferred.');
                }
                unset($cellCache);
            }
            unset($models, $model);
            $this->styleIndexes = $this->excelDates = [];
            gc_collect_cycles();
            gc_mem_caches();
            if (is_resource($spool)) {
                fclose($spool);
            }
            if ($cellCacheDirectory !== null && is_dir($cellCacheDirectory) && ! @rmdir($cellCacheDirectory)) {
                Log::warning('Weekly export cell cache directory cleanup deferred.');
            }
            foreach ([$spoolPath, $temporary] as $path) {
                if (is_string($path) && is_file($path)) {
                    unlink($path);
                }
            }
            $runtime = $diagnostics->finish();
            Log::info('Export workbook timing.', [
                'request_id' => $requestId, 'completed' => $completed,
                'last_phase' => $phase,
                'incomplete_phase_ms' => $completed ? null : round((hrtime(true) - $phaseStarted) / 1_000_000, 3),
                'durations_ms' => array_map(static fn (float $value): float => round($value, 3), $durations),
                'total_ms' => round((hrtime(true) - $started) / 1_000_000, 3),
                'estimated_cells' => $estimatedCells,
                'spool_bytes' => $spoolBytes,
                'cell_cache' => $cacheStats,
                'weekly_writer' => $firstOnly ? 'v6' : 'v7',
                'complete_rows' => $quantities?->completeRowCount() ?? 0,
                'report_type' => $requestedType,
                'streamed_cells' => $quantities?->count() ?? 0,
                'peak_mib' => round(memory_get_peak_usage(true) / 1048576, 1),
                'memory_limit_before' => $originalMemoryLimit,
                'memory_limit_after' => ini_get('memory_limit'),
                'runtime' => $runtime,
            ]);
        }
    }

    private function spool(User $actor, int $requestId, string $type, $stream, bool $allowEmpty = false): array
    {
        [$models, $carmaker] = $this->spoolRows($this->provider->batches($actor, $requestId, reportOnly: true, asArrays: true), $type, $stream, allowEmpty: $allowEmpty);
        if ($models === [] && $allowEmpty) {
            $carmaker = ['id' => (int) ExportRequest::query()->findOrFail($requestId)->CarMakerId];
        }
        $snapshots = $this->provider->outputSnapshots();
        if ($snapshots === []) {
            throw new ExportRejected('The selected report has no pinned output snapshots.');
        }
        $endpoints = WeeklyEndpointVariance::endpoints($snapshots);
        foreach ($models as &$model) {
            $model['endpoints'] = $endpoints;
        }
        unset($model);

        return [$models, $carmaker];
    }

    private function spoolRows(iterable $batches, string $type, $stream, bool $compact = true, bool $allowEmpty = false): array
    {
        $fieldNames = $type === self::ORDER_VARIANCE
            ? [...self::SPOOL_FIELDS, ...self::SPOOL_VARIANCE_FIELDS]
            : self::SPOOL_FIELDS;
        $fields = array_fill_keys($fieldNames, null);
        $columnKeys = [];
        $lastSr = $srKey = null;
        $models = [];
        $seenSnapshots = [];
        $carmaker = null;
        $lastProduct = $lastPair = null;
        $lastModel = $lastProductNo = $lastVersionId = $lastProductId = null;
        $product = $pair = null;
        $productNo = $pairNo = 0;
        $lastSource = null;
        $occurrences = $lanes = [];
        $laneCount = 0;
        foreach ($batches as $batch) {
            $buffer = '';
            foreach ($batch as $record) {
                $row = (array) $record;
                $carmaker ??= ['id' => $row['CarMakerId'], 'name' => $row['CarMakerName']];
                if ($row['CarMakerId'] !== $carmaker['id']) {
                    throw new LogicException('A workbook cannot contain multiple carmakers.');
                }
                $seenSnapshots[$row['SnapshotVersionId']] ??= [
                    'SnapshotVersionId' => $row['SnapshotVersionId'],
                    'SnapshotDate' => $row['SnapshotDate'],
                    'ActualUntilDate' => $row['ActualUntilDate'],
                ];
                if ($row['SrIssueDate'] !== null && $row['SrIssueDate'] < $row['ReportStartDate']) {
                    continue;
                }

                $row['_isOrder'] = (int) $row['EntryKind'] === 0 && $row['OrderDetailId'] !== null;
                if (! $row['_isOrder'] && $type === self::ORDER) {
                    continue;
                }
                $model = (int) $row['CarModelId'];
                if ($model !== $lastModel || $row['ProductNo'] !== $lastProductNo) {
                    $product = $compact ? ++$productNo : json_encode([$model, $row['ProductNo']], JSON_THROW_ON_ERROR);
                    $lastModel = $model;
                    $lastProductNo = $row['ProductNo'];
                }
                if ($product !== $lastProduct || $row['SnapshotVersionId'] !== $lastVersionId || $row['ProductId'] !== $lastProductId) {
                    $pair = $compact ? ++$pairNo : json_encode([$product, $row['SnapshotVersionId'], $row['ProductId']], JSON_THROW_ON_ERROR);
                    $lastVersionId = $row['SnapshotVersionId'];
                    $lastProductId = $row['ProductId'];
                }
                $models[$model] ??= ['name' => $row['CarModelName'], 'columns' => [], 'rows' => 5];
                if ($product !== $lastProduct) {
                    $models[$model]['rows'] += $type === self::ORDER_VARIANCE ? 4 : 2;
                    $lastProduct = $product;
                }
                if ($pair !== $lastPair) {
                    if ($row['_isOrder']) {
                        $models[$model]['rows'] += 2;
                    }
                    $occurrences = $lanes = [];
                    $laneCount = 0;
                    $lastPair = $pair;
                }
                $row['_product'] = $product;
                $row['_pair'] = $pair;
                $row['_column'] = null;
                $row['_lane'] = 0;
                if ($row['SrIssueDate'] !== null) {
                    $key = $row['EtdPort'] === null ? 'null' : ($columnKeys[$row['EtdPort']] ??= $this->column($row['EtdPort']));
                    if ($row['_isOrder']) {
                        if ($srKey === null || $lastSr !== $row['SrNumber']) {
                            $lastSr = $row['SrNumber'];
                            $srKey = json_encode($lastSr, JSON_THROW_ON_ERROR);
                        }
                        $ordinal = $occurrences[$srKey][$key] ?? 0;
                        $occurrences[$srKey][$key] = $ordinal + 1;
                        if (! isset($lanes[$srKey][$ordinal])) {
                            $lanes[$srKey][$ordinal] = $laneCount++;
                            if ($lanes[$srKey][$ordinal] > 0) {
                                $models[$model]['rows'] += 2;
                            }
                        }
                        $row['_lane'] = $lanes[$srKey][$ordinal];
                    }
                    $models[$model]['columns'][$key]['etd'] = $row['EtdPort'];
                    $row['_column'] = $key;
                    if ($type === self::ORDER_VARIANCE && $row['ActualVarianceDetailId'] !== null) {
                        $key = $row['ActualEtdPort'] === null ? 'null' : ($columnKeys[$row['ActualEtdPort']] ??= $this->column($row['ActualEtdPort']));
                        $models[$model]['columns'][$key]['etd'] = $row['ActualEtdPort'];
                    }
                }
                $source = $row['_weeklyKey'] ?? null;
                if ($compact && $source !== null && $source === $lastSource) {
                    $selected = [$row['_column'], $row['_lane'], $row['_isOrder'], $row['SrNumber'],
                        $row['OriginalQty'], $row['OriginalCum'], $row['SrIssueDate']];
                } elseif ($compact) {
                    $selected = [];
                    foreach (self::SPOOL_FIELDS as $field) {
                        if (! array_key_exists($field, $row)) {
                            throw new LogicException('Weekly spool row is missing required fields.');
                        }
                        $selected[] = $row[$field];
                    }
                } else {
                    $selected = array_intersect_key($row, $fields);
                }
                $lastSource = $source;
                $buffer .= json_encode($selected, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
            }
            if ($buffer !== '' && fwrite($stream, $buffer) !== strlen($buffer)) {
                throw new RuntimeException('Could not write export spool.');
            }
            unset($buffer);
            $this->capacity($models);
        }
        if ($allowEmpty && $models === []) {
            return [[], null];
        }
        if ($models === [] || $carmaker === null) {
            throw new ExportRejected('No export data matches the manifest filters.');
        }
        $endpoints = WeeklyEndpointVariance::endpoints($seenSnapshots);
        foreach ($models as &$model) {
            $model['endpoints'] = $endpoints;
            uasort($model['columns'], static fn (array $a, array $b): int => strcmp($a['etd'] ?? '', $b['etd'] ?? ''));
        }
        unset($model);

        return [$models, $carmaker];
    }

    private function column(?string $etd): string
    {
        return json_encode($etd, JSON_THROW_ON_ERROR);
    }

    private function write(Spreadsheet $book, $stream, array $models, string $type, ?WeeklyQuantityStream $quantities = null, bool $wholeRows = true): void
    {
        $this->styleIndexes = $this->excelDates = [];
        $models = $this->worksheetTitles($models);
        $sheet = null;
        $modelId = $product = $pair = null;
        $rowNumber = 6;
        $columns = $summary = $pairRows = [];
        $columnNumbers = [];
        $endpoints = [];
        $pairRow = 0;
        $pending = [];
        $sheetNo = 0;
        $styles = $diffStyles = $identityStyles = [];
        $productIdentity = null;
        $hasOrders = false;
        foreach ($this->historicalRows($stream) as $row) {
            if ($pending !== [] && $pair !== $row['_pair']) {
                $followed = $row['_isOrder'] && $modelId === (int) $row['CarModelId'];
                $this->flushQuantities($quantities, $sheet, $sheetNo, $pending, $styles, $columnNumbers, $followed);
                $pending = [];
            }
            if ($product !== $row['_product']) {
                if ($sheet !== null) {
                    $this->finishProduct($sheet, $rowNumber, $summary, $columns, $type, $hasOrders ? null : $productIdentity, $endpoints, $quantities, $sheetNo, $diffStyles);
                }
                if ($modelId !== (int) $row['CarModelId']) {
                    $modelId = (int) $row['CarModelId'];
                    $sheetNo++;
                    $styles = $diffStyles = $identityStyles = [];
                    [$sheet, $columns] = $this->sheet($book, $modelId, $models[$modelId]);
                    $endpoints = $models[$modelId]['endpoints'];
                    $rowNumber = 6;
                }
                $product = $row['_product'];
                $productIdentity = $row;
                $hasOrders = false;
                $summary = [];
            }
            if ($type === self::ORDER_VARIANCE) {
                WeeklyEndpointVariance::record($summary, $row, $endpoints);
            }
            if (! $row['_isOrder']) {
                $this->memoryGuard();

                continue;
            }
            $hasOrders = true;
            if ($pair !== $row['_pair']) {
                $pair = $row['_pair'];
                $pairRows = [];
            }
            if (! isset($pairRows[$row['_lane']])) {
                $pairRows[$row['_lane']] = $rowNumber;
                $pairRow = $rowNumber;
                $rowNumber += 2;
                $this->assertLastRow($rowNumber - 1);
                $identityStyle = ['fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DDEBF7']]];
                $review = WeeklyReviewComment::shouldShow($row['Classification'], $row['ReviewReason']);
                $prefix = $quantities !== null && $identityStyles !== []
                    ? $this->identityXml($row, $pairRow, $identityStyles, $review, $wholeRows)
                    : null;
                if ($prefix === null || $review) {
                    $this->text($sheet, 'A'.$pairRow, $row['SourceCarName']);
                    $this->styleCell($sheet, 'A'.$pairRow, 'identity', $identityStyle);
                    $this->text($sheet, 'B'.$pairRow, $row['ProductNo']);
                }
                if ($prefix !== null) {
                    $pending[$pairRow]['identityCount'] = $review ? 4 : 6;
                    $pending[$pairRow]['identity'] = $prefix;
                } else {
                    foreach (['C' => $row['CvCode'], 'D' => $row['Family'], 'F' => $row['SrNumber']] as $column => $value) {
                        $this->text($sheet, $column.$pairRow, $value);
                        $this->styleCell($sheet, $column.$pairRow, 'identity', $identityStyle);
                    }
                    $this->date($sheet, 'E'.$pairRow, $row['SnapshotDate'], 'dd/mm/yyyy');
                    if ($quantities !== null && $identityStyles === [] && $row['SnapshotDate'] !== null) {
                        foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $column) {
                            $index = $sheet->getCell($column.$pairRow)->getXfIndex();
                            $identityStyles[$column] = $index;
                            $quantities->useStyle($index);
                        }
                    }
                }
                if ($wholeRows && $quantities !== null) {
                    $pending[$pairRow]['label'] = 'Qty';
                    $pending[$pairRow + 1]['label'] = 'Cum';
                } else {
                    $this->text($sheet, 'G'.$pairRow, 'Qty');
                    $this->text($sheet, 'G'.($pairRow + 1), 'Cum');
                }
                if ($review) {
                    $sheet->getComment('B'.$pairRow)->getText()->createTextRun($row['Classification'].': '.($row['ReviewReason'] ?? ''));
                }
            }
            $pairRow = $pairRows[$row['_lane']];
            if ($row['_column'] !== null) {
                $column = $columns[$row['_column']];
                $baseColor = HistoricalOrderHighlight::baseFill($row['SrIssueDate'], $row['ActualUntilDate']);
                foreach (['OriginalQty', 'OriginalCum'] as $offset => $field) {
                    $valueRow = $pairRow + $offset;
                    $value = $row[$field];
                    $changed = $row['_revised'][$offset];
                    $color = $changed ? HistoricalOrderHighlight::REVISED_FILL : $baseColor;
                    if ($value === null) {
                        continue;
                    }

                    $format = preg_match('/\.[0-9]*[1-9]/', (string) $value) ? self::NUMBER_FORMAT : '#,##0';
                    if ($quantities !== null) {
                        $pending[$valueRow][$column] = [(string) $value, $format, $color, $changed];
                    } else {
                        $this->quantityCell($sheet, $column.$valueRow, $value, $format, $color, $changed);
                    }
                }
            }
            $this->memoryGuard();
        }
        if ($pending !== []) {
            $this->flushQuantities($quantities, $sheet, $sheetNo, $pending, $styles, $columnNumbers);
        }
        if ($sheet !== null) {
            $this->finishProduct($sheet, $rowNumber, $summary, $columns, $type, $hasOrders ? null : $productIdentity, $endpoints, $quantities, $sheetNo, $diffStyles);
        }
    }

    private function identityXml(array $record, int $row, array $styles, bool $review, bool $wholeRows): ?string
    {
        $snapshot = $record['SnapshotDate'];
        if ($snapshot === null || (! $wholeRows && ($record['CvCode'] === null || $record['Family'] === null || $record['SrNumber'] === null))) {
            return null;
        }
        $xml = '';
        $fields = ['C' => 'CvCode', 'D' => 'Family', 'E' => 'SnapshotDate', 'F' => 'SrNumber'];
        if (! $review) {
            $fields = ['A' => 'SourceCarName', 'B' => 'ProductNo'] + $fields;
        }
        foreach ($fields as $column => $field) {
            $value = $record[$field];
            $xml .= '<c r="'.$column.$row.'" s="'.$styles[$column].'"';
            if ($value === null && $column !== 'B') {
                $xml .= '/>';
            } elseif ($column === 'E') {
                $date = $this->excelDates[$snapshot] ??= Date::PHPToExcel(new DateTimeImmutable($snapshot, new DateTimeZone('UTC')));
                $xml .= ' t="n"><v>'.$date.'</v></c>';
            } else {
                $value = (string) $value;
                if ($value === '' || strlen($value) > 32767 || preg_match('/[\x00-\x1f]|_x[0-9a-f]{4}_/i', $value)) {
                    return null;
                }
                $text = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $xml .= ' t="inlineStr"><is><t xml:space="preserve">'.$text.'</t></is></c>';
            }
        }

        return $xml;
    }

    private function quantityCell(Worksheet $sheet, string $address, string $value, string $format, ?string $color, bool $changed): int
    {
        $cell = $sheet->getCellCollection()->has($address)
            ? $sheet->getCell($address) : $sheet->createNewCell($address);
        $cell = ExcelReportNumbers::write($sheet, $cell, $value);
        if ($color !== null || $format !== '#,##0') {
            $attributes = ['numberFormat' => ['formatCode' => $format]];
            if ($color !== null) {
                $attributes['fill'] = ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $color]];
            }
            if ($changed) {
                $attributes['font'] = ['color' => ['rgb' => '000000']];
            }
            $this->styleCell($sheet, $cell, 'quantity-'.$format.'-'.$color, $attributes);
        }

        return $cell->getXfIndex();
    }

    private function flushQuantities(WeeklyQuantityStream $stream, Worksheet $sheet, int $sheetNo, array $pending, array &$styles, array &$columnNumbers, bool $followed = false): void
    {
        ksort($pending, SORT_NUMERIC);
        foreach ($pending as $row => $cells) {
            $prefix = $cells['identity'] ?? '';
            $extra = $cells['identityCount'] ?? 0;
            $label = $cells['label'] ?? null;
            unset($cells['identity'], $cells['identityCount'], $cells['label']);
            $xml = [];
            foreach ($cells as $column => [$value, $format, $color, $changed]) {
                $style = $styles[$format][$color ?? ''][(int) $changed] ?? null;
                if ($style === null || ! ExcelReportNumbers::canStream($value)) {
                    if ($label !== null) {
                        $this->text($sheet, 'G'.$row, $label);
                    }
                    foreach ($cells as $letter => [$number, $pattern, $fill, $revision]) {
                        $index = $this->quantityCell($sheet, $letter.$row, $number, $pattern, $fill, $revision);
                        $stream->useStyle($index);
                        $styles[$pattern][$fill ?? ''][(int) $revision] = $index;
                    }
                    if ($extra > 0) {
                        $stream->append($sheetNo, $row, '', $extra, $prefix);
                    }
                    continue 2;
                }
                $xml[$columnNumbers[$column] ??= Coordinate::columnIndexFromString($column)] = '<c r="'.$column.$row.'" s="'.$style.'" t="n"><v>'.$value.'</v></c>';
            }
            ksort($xml, SORT_NUMERIC);
            if ($label !== null) {
                if ($followed && ($label === 'Cum' || $extra === 6)) {
                    $item = '<c r="G'.$row.'" t="inlineStr"><is><t>'.$label.'</t></is></c>';
                    $stream->completeRow($sheetNo, $row, $prefix.$item.implode('', $xml), count($xml) + $extra + 1);
                    continue;
                }
                $this->text($sheet, 'G'.$row, $label);
            }
            if ($xml !== [] || $extra > 0) {
                $stream->append($sheetNo, $row, implode('', $xml), count($xml) + $extra, $prefix);
            }
        }
    }

    private function decodeSpoolRow(string $line, ?array &$header): array
    {
        $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new RuntimeException('Invalid Weekly spool row.');
        }
        if (! array_is_list($data)) {
            $header = null;

            return $data;
        }
        $width = count($data);
        if ($width === 7 && $header !== null) {
            $row = $header;
            [$row['_column'], $row['_lane'], $row['_isOrder'], $row['SrNumber'],
                $row['OriginalQty'], $row['OriginalCum'], $row['SrIssueDate']] = $data;

            return $row;
        }
        if ($width === count(self::SPOOL_FIELDS)) {
            return $header = array_combine(self::SPOOL_FIELDS, $data);
        }
        if ($width === count(self::SPOOL_FIELDS) + count(self::SPOOL_VARIANCE_FIELDS)) {
            return array_combine([...self::SPOOL_FIELDS, ...self::SPOOL_VARIANCE_FIELDS], $data);
        }
        throw new RuntimeException('Invalid Weekly spool row width.');
    }

    private function historicalRows($stream): iterable
    {
        $product = $version = $header = null;
        $rows = $current = $previous = [];
        $hasOrders = false;
        while (($line = fgets($stream)) !== false) {
            $row = $this->decodeSpoolRow($line, $header);
            if ($product !== $row['_product'] || $version !== $row['SnapshotVersionId']) {
                yield from $this->highlightSnapshot($rows, $current, $previous);
                $previous = $product !== $row['_product'] ? [] : ($hasOrders ? $current : $previous);
                $rows = $current = [];
                $hasOrders = false;
                $product = $row['_product'];
                $version = $row['SnapshotVersionId'];
            }
            $rows[] = $row;
            $hasOrders = $hasOrders || $row['_isOrder'];
            if ($row['_isOrder'] && $row['_column'] !== null) {
                HistoricalOrderHighlight::record($current, $row['_column'], $row['SrIssueDate'], $row['OriginalQty'], $row['OriginalCum']);
            }
            if (count($rows) % 500 === 0) {
                $this->memoryGuard();
            }
        }
        if (! feof($stream)) {
            throw new RuntimeException('Could not read export spool.');
        }
        yield from $this->highlightSnapshot($rows, $current, $previous);
    }

    private function highlightSnapshot(array $rows, array $current, array $previous): iterable
    {
        foreach ($rows as $row) {
            $row['_revised'] = [false, false];
            if ($row['_isOrder'] && $row['_column'] !== null) {
                $before = HistoricalOrderHighlight::previous(
                    $current, $previous, $row['_column'], $row['SrIssueDate'], $row['ActualUntilDate'],
                );
                $row['_revised'] = [
                    $row['OriginalQty'] !== $before[0] && HistoricalOrderHighlight::changed($row['OriginalQty'], $before[0]),
                    $row['OriginalCum'] !== $before[1] && HistoricalOrderHighlight::changed($row['OriginalCum'], $before[1]),
                ];
            }
            yield $row;
        }
    }

    private function worksheetTitles(array $models): array
    {
        $reserved = $used = $nextSuffix = [];
        foreach ($models as &$model) {
            $name = str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $model['name']);
            $name = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $name), " '\t\r\n");
            $model['title'] = rtrim(mb_substr($name === '' ? 'Model' : $name, 0, 31), "'");
            $reserved[mb_strtolower($model['title'])] = true;
        }
        unset($model);

        foreach ($models as &$model) {
            $base = $title = $model['title'];
            $key = mb_strtolower($base);
            if (isset($used[$key])) {
                $number = $nextSuffix[$key] ?? 2;
                do {
                    $suffix = '-'.$number++;
                    $title = mb_substr($base, 0, 31 - strlen($suffix)).$suffix;
                    $candidate = mb_strtolower($title);
                } while (isset($reserved[$candidate]) || isset($used[$candidate]));
                $nextSuffix[$key] = $number;
            }
            $model['title'] = $title;
            $used[mb_strtolower($title)] = true;
        }
        unset($model);

        return $models;
    }

    private function sheet(Spreadsheet $book, int $modelId, array $model): array
    {
        $sheet = $book->createSheet();
        $sheet->setTitle($model['title']);
        $sheet->freezePane('I6');
        $sheet->getSheetView()->setZoomScale(90);
        foreach (['A' => 'CARNAME', 'B' => 'Prod no', 'C' => 'CV', 'D' => 'FAMILY', 'E' => 'S/R ISSUE', 'F' => 'SR No.', 'G' => 'Item', 'H' => 'ETD PORT'] as $column => $label) {
            $this->text($sheet, $column.'5', $label);
        }
        foreach (['A' => 19, 'B' => 17, 'C' => 9, 'D' => 12, 'E' => 15, 'F' => 32, 'G' => 12, 'H' => 13] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $columns = [];
        $index = 9;
        foreach ($model['columns'] as $key => $period) {
            $column = Coordinate::stringFromColumnIndex($index++);
            $columns[$key] = $column;
            $sheet->getColumnDimension($column)->setWidth(11);
            $this->date($sheet, $column.'5', $period['etd'], 'm/d');
        }
        $started = hrtime(true);
        $last = Coordinate::stringFromColumnIndex(max(9, $index - 1));
        $sheet->getStyle('A1')->getFont()->setBold(true);
        $sheet->getStyle('A5:'.$last.'5')->getFont()->setBold(true);
        $sheet->getStyle('H5:'.$last.'5')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F8CBAD');
        $sheet->getStyle('I:'.$last)->getNumberFormat()->setFormatCode('#,##0');

        foreach ($columns as $column) {
            $sheet->getStyle($column.'4')->getNumberFormat()->setFormatCode('General');
            $sheet->getStyle($column.'5')->getNumberFormat()->setFormatCode('m/d');
        }

        $this->stylingNanoseconds += hrtime(true) - $started;

        return [$sheet, $columns];
    }

    private function finishProduct(Worksheet $sheet, int &$row, array $summary, array $columns, string $type, ?array $identity = null, array $endpoints = [], ?WeeklyQuantityStream $stream = null, int $sheetNo = 0, array &$styles = []): void
    {
        if ($type === self::ORDER_VARIANCE) {
            $summary = WeeklyEndpointVariance::summarize($summary, $endpoints);
            if ($identity !== null) {
                foreach (['A' => 'SourceCarName', 'B' => 'ProductNo', 'C' => 'CvCode', 'D' => 'Family'] as $column => $field) {
                    $this->text($sheet, $column.$row, $identity[$field]);
                }
                if (! WeeklyReviewComment::isPeriodOnly($identity['Classification'], $identity['ReviewReason'])) {
                    $sheet->getComment('B'.$row)->getText()->createTextRun(
                        $identity['Classification'].': '.($identity['ReviewReason'] ?? '')
                    );
                }
            }
            $counts = $diffRows = [];
            $height = 2;
            ksort($summary, SORT_STRING);
            foreach ($summary as $value) {
                $column = $columns[$value['key']];
                $offset = 2 * ($counts[$column] ?? 0);
                $counts[$column] = ($counts[$column] ?? 0) + 1;
                $target = $row + $offset;
                $height = max($height, $offset + 2);
                $this->assertLastRow($target + 1);
                $diffRows[$target][$column] = $value['delta'];
                $diffRows[$target + 1][$column] = $value['percent'];
            }
            ksort($diffRows, SORT_NUMERIC);
            foreach ($diffRows as $line => $values) {
                $this->writeDiffLine($sheet, $line, $values, ($line - $row) % 2 === 1, $stream, $sheetNo, $styles);
            }
            $this->assertLastRow($row + $height - 1);
            for ($offset = 0; $offset < $height; $offset += 2) {
                foreach (['Diff QTY', 'Diff %'] as $line => $label) {
                    $address = 'G'.($row + $offset + $line);
                    $this->text($sheet, $address, $label);
                    $this->styleCell($sheet, $address, 'bold', ['font' => ['bold' => true]]);
                }
            }
            $row += $height;
        }
        $row += 2;
    }

    private function writeDiffLine(Worksheet $sheet, int $row, array $values, bool $percent, ?WeeklyQuantityStream $stream, int $sheetNo, array &$styles): void
    {
        $variant = $percent ? 'percent' : 'variance';
        $format = $percent ? '0%' : '#,##0';
        $xml = [];
        $native = $stream === null;
        foreach ($values as $column => $value) {
            if ($value !== null && str_contains($value, '.')) {
                $value = rtrim(rtrim($value, '0'), '.');
                $values[$column] = $value = ($value === '' || $value === '-') ? '0' : $value;
            }
            $style = $styles[$variant][(int) ($value === 'N/A')] ?? null;
            if ($native || $style === null || $value === null || ($value !== 'N/A' && ! ExcelReportNumbers::canStream($value))) {
                $native = true;
                continue;
            }
            $body = $value === 'N/A' ? 't="inlineStr"><is><t>N/A</t></is>' : 't="n"><v>'.$value.'</v>';
            $xml[Coordinate::columnIndexFromString($column)] = '<c r="'.$column.$row.'" s="'.$style.'" '.$body.'</c>';
        }
        if (! $native) {
            ksort($xml, SORT_NUMERIC);
            $stream->append($sheetNo, $row, implode('', $xml), count($xml));

            return;
        }
        foreach ($values as $column => $value) {
            $address = $column.$row;
            if ($value === 'N/A') {
                $cell = $sheet->getCell($address)->setValueExplicit($value, DataType::TYPE_STRING);
                $this->styleCell($sheet, $cell, 'na-right', ['alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT]]);
            } else {
                $cell = ExcelReportNumbers::write($sheet, $address, $value, $percent) ?? $sheet->getCell($address);
            }
            $this->styleCell($sheet, $cell, $variant, [
                'font' => ['bold' => true], 'numberFormat' => ['formatCode' => $format],
            ]);
            $index = $cell->getXfIndex();
            $styles[$variant][(int) ($value === 'N/A')] = $index;
            $stream?->useStyle($index);
        }
    }

    private function assertLastRow(int $row): void
    {
        if ($row > 1048576) {
            throw new ExportRejected('CarMaker workbook exceeds Excel capacity; narrow the export filters.');
        }
    }

    private function text(Worksheet $sheet, string $cell, ?string $value): void
    {
        if ($value !== null) {
            if (mb_strlen($value) > 32767) {
                throw new ExportRejected('Text exceeds Excel cell capacity.');
            }
            $sheet->getCell($cell)->setValueExplicit($value, DataType::TYPE_STRING);
        }
    }

    private function date(Worksheet $sheet, string $cell, ?string $value, string $format): void
    {
        if ($value !== null) {
            $date = $this->excelDates[$value] ??= Date::PHPToExcel(new DateTimeImmutable($value, new DateTimeZone('UTC')));
            $dateCell = $sheet->getCell($cell)->setValueExplicit($date, DataType::TYPE_NUMERIC);
            $this->styleCell($sheet, $dateCell, 'date-'.$format, ['numberFormat' => ['formatCode' => $format]]);
        }
    }

    private function styleCell(Worksheet $sheet, string|Cell $address, string $variant, array $attributes): void
    {
        $started = hrtime(true);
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
        $this->stylingNanoseconds += hrtime(true) - $started;
    }

    private function capacity(array $models): void
    {
        foreach ($models as $model) {
            $columns = max(9, 8 + count($model['columns']));
            if ($columns > 16384 || $model['rows'] > 1048576) {
                throw new ExportRejected('CarMaker workbook exceeds Excel capacity; narrow the export filters.');
            }
        }
        $this->memoryGuard();
    }

    private function temporaryPath(string $directory, string $prefix): string
    {
        $path = $directory.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(16)).'.tmp';
        $handle = fopen($path, 'x+b');
        if ($handle === false) {
            throw new RuntimeException('Could not create private temporary export file.');
        }
        fclose($handle);

        return $path;
    }

    private static function useCellCache(int $estimatedCells, int $availableBytes): bool
    {
        $budgetCells = intdiv(max(0, $availableBytes - 96 * 1024 * 1024), 1024);

        return $estimatedCells >= self::LARGE_WORKBOOK_CELLS || $estimatedCells > $budgetCells;
    }

    private function availableMemory(): int
    {
        return $this->memoryLimit < 0 ? 256 * 1024 * 1024 : max(0, $this->memoryLimit - memory_get_usage(true));
    }

    private function memoryGuard(): void
    {
        if ($this->availableMemory() < 16 * 1024 * 1024) {
            throw new ExportRejected('Workbook memory reserve exhausted; narrow the export filters.');
        }
    }
}
