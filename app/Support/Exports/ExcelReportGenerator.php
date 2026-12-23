<?php

namespace App\Support\Exports;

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

   private const int LARGE_WORKBOOK_CELLS = 1_200_000;

    private static bool $building = false;

    private array $styleIndexes = [];

    private array $excelDates = [];

    private int $stylingNanoseconds = 0;

    private int $memoryLimit = 0;

    // Stable positional schema for the private temporary spool. This is not
    // an Excel schema and is never published or stored in the database.
    private const array SPOOL_FIELDS = [
        '_product', '_pair', '_column', '_lane', '_isOrder', 'CarModelId', 'SourceCarName', 'ProductNo',
        'CvCode', 'Family', 'SnapshotDate', 'Classification', 'ReviewReason', 'SrNumber',
        'OriginalQty', 'OriginalCum', 'SrIssueDate', 'ActualUntilDate', 'SnapshotVersionId', 'ProductId',
    ];

    private const array SPOOL_VARIANCE_FIELDS = ['ActualVarianceDetailId', 'ActualEtdPort'];

    public function __construct(private readonly ExportDataProvider $provider) {}

    /** @return array{FilePath: string, FileName: string, FileSize: int, ReportType: string} */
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
        $targetMemoryLimit = 768 * 1024 * 1024;
        $originalMemoryLimit = (string) ini_get('memory_limit');
        $currentMemoryLimit = ini_parse_quantity($originalMemoryLimit);

        if ($currentMemoryLimit !== -1 && $currentMemoryLimit < $targetMemoryLimit) {
            if (ini_set('memory_limit', '768M') === false) {
                self::$building = false;
                throw new ExportRejected(
                    'Export membutuhkan batas memori worker minimal 768 MB.'
                );
            }
        }
        $this->memoryLimit = ini_parse_quantity((string) ini_get('memory_limit'));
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
        $cellCachePath = null;
        $cacheStats = null;
        $estimatedCells = 0;
        $gcDeferred = false;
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
            // ETD PORT adds a header, not a populated data column. Keep the
            // established workload estimate for the memory/cache/GC policy.
            foreach ($models as $model) {
                $estimatedCells += $model['rows'] * max(8, 7 + count($model['columns']));
            }
            if ($estimatedCells >= self::LARGE_WORKBOOK_CELLS) {
                // Use the same bounded, exact-byte cache proven on Monthly.
                // The existing orphan cleanup recognizes rows-*.tmp files.
                $cellCachePath = $directory.DIRECTORY_SEPARATOR.'rows-'.bin2hex(random_bytes(16)).'.tmp';
                $previousCellCache = Settings::getCache();
                $cellCache = new MonthlySpreadsheetCellCache($cellCachePath);
                Settings::setCache($cellCache);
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
            if (
                    $cellCache === null
                    && $estimatedCells >= 500_000
                    && $estimatedCells <= 1_050_000
                    && memory_get_usage(true) <= 64 * 1024 * 1024
                    && gc_enabled()
                ) {
                    gc_disable();
                    $gcDeferred = true;
                }
            if ($firstOnly && $models === []) {
                $sheet = $book->createSheet();
                $sheet->setTitle($title);
                $sheet->setCellValue('A1', $title);
                $sheet->setCellValue('A2', 'Tidak ada produk yang memenuhi kriteria pada periode dan filter ini.');
                $sheet->getColumnDimension('A')->setWidth(80);
            } else {
                $this->write($book, $spool, $models, $type);
            }
            $durations['cell_writing_ms'] = (hrtime(true) - $phaseStarted - $this->stylingNanoseconds) / 1_000_000;
            $durations['styling_merge_ms'] = $this->stylingNanoseconds / 1_000_000;
            if ($progress !== null) {
                $progress(2);
            }
            $diagnostics->phase('writer_setup');
            $book->setActiveSheetIndex(0);
            $cellCache?->beginSequentialSave();
            $this->memoryGuard();
            $temporary = $this->temporaryPath($directory, 'xlsx-');
            $writer = new Xlsx($book);
            $writer->setPreCalculateFormulas(false);
            $phase = 'save_xlsx';
            $diagnostics->phase($phase);
            $phaseStarted = hrtime(true);
            $writer->save($temporary);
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
            if ($gcDeferred) {
                gc_enable();
            }

            $diagnostics->phase('cleanup');
            self::$building = false;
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
                $cellCachePath = null; // orphan cleanup handles any remaining file
            }
            unset($models, $model);
            $this->styleIndexes = $this->excelDates = [];
            gc_collect_cycles();
            gc_mem_caches();
            if (is_resource($spool)) {
                fclose($spool);
            }
            foreach ([$spoolPath, $temporary, $cellCachePath] as $path) {
                if (is_string($path) && is_file($path)) {
                    unlink($path);
                }
            }
            $runtime = $diagnostics->finish();
            // Never lower PHP below the current allocated memory. A worker
            // retaining that much memory will be recycled by Laravel anyway.
            $originalBytes = ini_parse_quantity($originalMemoryLimit);
            if ((string) ini_get('memory_limit') !== $originalMemoryLimit
                && ($originalBytes < 0 || memory_get_usage(true) + 16 * 1024 * 1024 < $originalBytes)) {
                ini_set('memory_limit', $originalMemoryLimit);
            }
            Log::info('Export workbook timing.', [
                'request_id' => $requestId, 'completed' => $completed,
                'last_phase' => $phase,
                'incomplete_phase_ms' => $completed ? null : round((hrtime(true) - $phaseStarted) / 1_000_000, 3),
                'durations_ms' => array_map(static fn (float $value): float => round($value, 3), $durations),
                'total_ms' => round((hrtime(true) - $started) / 1_000_000, 3),
                'estimated_cells' => $estimatedCells,
                'spool_bytes' => $spoolBytes,
                'cell_cache' => $cacheStats,
                'memory_limit_before' => $originalMemoryLimit,
                'memory_limit_after' => ini_get('memory_limit'),
                'runtime' => $runtime,
            ]);
        }
    }

    /** @param resource $stream */
    private function spool(User $actor, int $requestId, string $type, $stream, bool $allowEmpty = false): array
    {
        [$models, $carmaker] = $this->spoolRows($this->provider->batches($actor, $requestId, reportOnly: true), $type, $stream, allowEmpty: $allowEmpty);
        if ($models === [] && $allowEmpty) {
            $carmaker = ['id' => (int) \App\Models\ExportRequest::query()->findOrFail($requestId)->CarMakerId];
        }
        // Always use the manifest, never shrink the selected range because a filter
        // or missing product removes rows from the first or last snapshot.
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

    /** @param iterable<list<object>> $batches
     * @param  resource  $stream
     */
    private function spoolRows(iterable $batches, string $type, $stream, bool $compact = true, bool $allowEmpty = false): array
    {
        $fieldNames = $type === self::ORDER_VARIANCE
            ? [...self::SPOOL_FIELDS, ...self::SPOOL_VARIANCE_FIELDS]
            : self::SPOOL_FIELDS;
        $fields = array_fill_keys($fieldNames, null);
        $models = [];
        $seenSnapshots = [];
        $carmaker = null;
        $lastProduct = $lastPair = null;
        $lastModel = $lastProductNo = $lastVersionId = $lastProductId = null;
        $product = $pair = null;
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
                    $product = json_encode([$model, $row['ProductNo']], JSON_THROW_ON_ERROR);
                    $lastModel = $model;
                    $lastProductNo = $row['ProductNo'];
                }
                if ($product !== $lastProduct || $row['SnapshotVersionId'] !== $lastVersionId || $row['ProductId'] !== $lastProductId) {
                    $pair = json_encode([$product, $row['SnapshotVersionId'], $row['ProductId']], JSON_THROW_ON_ERROR);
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
                    $key = $this->column($row['EtdPort']);
                    if ($row['_isOrder']) {
                        $srKey = json_encode($row['SrNumber'], JSON_THROW_ON_ERROR);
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
                        $key = $this->column($row['ActualEtdPort']);
                        $models[$model]['columns'][$key]['etd'] = $row['ActualEtdPort'];
                    }
                }
                $selected = array_intersect_key($row, $fields);
                if ($compact) {
                    // array_replace preserves the fixed schema order even
                    // when PDO returns columns in a different order.
                    // No casting, rounding or conversion of cell values.
                    if (count($selected) !== count($fields)) {
                        throw new LogicException('Weekly spool row is missing required fields.');
                    }
                    $selected = array_values(array_replace($fields, $selected));
                }
                $buffer .= json_encode($selected, JSON_THROW_ON_ERROR)."\n";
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

    /** @param resource $stream */
    private function write(Spreadsheet $book, $stream, array $models, string $type): void
    {
        $this->styleIndexes = $this->excelDates = [];
        $models = $this->worksheetTitles($models);
        $sheet = null;
        $modelId = $product = $pair = null;
        $rowNumber = 6;
        $columns = $summary = $pairRows = [];
        $endpoints = [];
        $pairRow = 0;
        $productIdentity = null;
        $hasOrders = false;
        foreach ($this->historicalRows($stream) as $row) {
            if ($product !== $row['_product']) {
                if ($sheet !== null) {
                    $this->finishProduct($sheet, $rowNumber, $summary, $columns, $type, $hasOrders ? null : $productIdentity, $endpoints);
                }
                if ($modelId !== (int) $row['CarModelId']) {
                    $modelId = (int) $row['CarModelId'];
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
                foreach (['A' => $row['SourceCarName'], 'B' => $row['ProductNo'], 'C' => $row['CvCode'], 'D' => $row['Family']] as $column => $value) {
                    $this->text($sheet, $column.$pairRow, $value);
                    if ($column !== 'B') {
                        $this->styleCell($sheet, $column.$pairRow, 'identity', $identityStyle);
                    }
                }
                $this->date($sheet, 'E'.$pairRow, $row['SnapshotDate'], 'dd/mm/yyyy');
                $this->text($sheet, 'F'.$pairRow, $row['SrNumber']);
                $this->styleCell($sheet, 'F'.$pairRow, 'identity', $identityStyle);
                $this->text($sheet, 'G'.$pairRow, 'Qty');
                $this->text($sheet, 'G'.($pairRow + 1), 'Cum');
                if (WeeklyReviewComment::shouldShow($row['Classification'], $row['ReviewReason'])) {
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

                    $address = $column.$valueRow;
                    $cell = $sheet->getCellCollection()->has($address)
                        ? $sheet->getCell($address) : $sheet->createNewCell($address);
                    $cell = ExcelReportNumbers::write($sheet, $cell, $value);
                    $format = preg_match('/\.[0-9]*[1-9]/', (string) $value) ? self::NUMBER_FORMAT : '#,##0';

                    if ($color === null && $format === '#,##0') {
                        continue;
                    }
                    $attributes = ['numberFormat' => ['formatCode' => $format]];
                    if ($color !== null) {
                        $attributes['fill'] = ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $color]];
                    }
                    if ($changed) {
                        $attributes['font'] = ['color' => ['rgb' => '000000']];
                    }
                    $this->styleCell($sheet, $cell, 'quantity-'.$format.'-'.$color, $attributes);
                }
            }
            $this->memoryGuard();
        }
        if ($sheet !== null) {
            $this->finishProduct($sheet, $rowNumber, $summary, $columns, $type, $hasOrders ? null : $productIdentity, $endpoints);
        }
    }

    private function decodeSpoolRow(string $line): array
    {
        $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new RuntimeException('Invalid Weekly spool row.');
        }
        // Keep associative rows readable for existing regression fixtures.
        if (! array_is_list($data)) {
            return $data;
        }
        $width = count($data);
        if ($width === count(self::SPOOL_FIELDS)) {
            return array_combine(self::SPOOL_FIELDS, $data);
        }
        if ($width === count(self::SPOOL_FIELDS) + count(self::SPOOL_VARIANCE_FIELDS)) {
            return array_combine([...self::SPOOL_FIELDS, ...self::SPOOL_VARIANCE_FIELDS], $data);
        }
        throw new RuntimeException('Invalid Weekly spool row width.');
    }

    /**
     * Read the ordered spool one product/snapshot at a time, preserving its row
     * sequence. Complete each period map before testing changes so duplicates
     * cannot accidentally be compared as a unique record.
     *
     * @param resource $stream
     */
    private function historicalRows($stream): iterable
    {
        $product = $version = null;
        $rows = $current = $previous = [];
        $hasOrders = false;
        while (($line = fgets($stream)) !== false) {
            $row = $this->decodeSpoolRow($line);
            if ($product !== $row['_product'] || $version !== $row['SnapshotVersionId']) {
                yield from $this->highlightSnapshot($rows, $current, $previous);
                // Comparison-only snapshots have no visible order pair.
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
                    HistoricalOrderHighlight::changed($row['OriginalQty'], $before[0]),
                    HistoricalOrderHighlight::changed($row['OriginalCum'], $before[1]),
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

        // Reserve every original title so a generated suffix cannot rename a unique sheet.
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

    private function finishProduct(Worksheet $sheet, int &$row, array $summary, array $columns, string $type, ?array $identity = null, array $endpoints = []): void
    {
        if ($type === self::ORDER_VARIANCE) {
            $summary = WeeklyEndpointVariance::summarize($summary, $endpoints);
            // Identify comparison-only products on their variance block, never as an order pair.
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
            $counts = [];
            $height = 2;
            ksort($summary, SORT_STRING);
            foreach ($summary as $value) {
                $column = $columns[$value['key']];
                $offset = 2 * ($counts[$column] ?? 0);
                $counts[$column] = ($counts[$column] ?? 0) + 1;
                $target = $row + $offset;
                $height = max($height, $offset + 2);
                $this->assertLastRow($target + 1);
                $cell = $this->writeComparisonValue($sheet, $column.$target, $value['delta']);
                $this->styleCell($sheet, $cell ?? $column.$target, 'variance', [
                    'font' => ['bold' => true], 'numberFormat' => ['formatCode' => '#,##0'],
                ]);
                $cell = $this->writeComparisonValue($sheet, $column.($target + 1), $value['percent'], true);
                $this->styleCell($sheet, $cell ?? $column.($target + 1), 'percent', [
                    'font' => ['bold' => true], 'numberFormat' => ['formatCode' => '0%'],
                ]);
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

   private function writeComparisonValue(Worksheet $sheet, string $address, ?string $value, bool $percent = false): ?Cell
        {
            if ($value === 'N/A') {
                $cell = $sheet->getCell($address)
                    ->setValueExplicit($value, DataType::TYPE_STRING);

                $this->styleCell($sheet, $cell, 'na-right', [
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_RIGHT,
                    ],
                ]);

                return $cell;
            }

            // Remove only redundant fractional zeros before the Excel precision
            // check. Keep numeric values exact; round presentation via formats.
            if ($value !== null && str_contains($value, '.')) {
                $value = rtrim(rtrim($value, '0'), '.');
                if ($value === '' || $value === '-') {
                    $value = '0';
                }
            }

            return ExcelReportNumbers::write($sheet, $address, $value, $percent);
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