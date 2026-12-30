<?php

use App\Support\Exports\ExcelReportGenerator;
use App\Support\Exports\ExcelReportNumbers;
use Illuminate\Database\SqlServerConnection;
use Illuminate\Support\Facades\DB;
use App\Support\Exports\WeeklyRowReader;
use App\Support\Exports\ExportDataProvider;
use App\Support\Monthly\MonthlyExcelReportGenerator;
use App\Support\Monthly\MonthlyReportDataProvider;
use App\Support\Exports\WeeklyQuantityStream;
use App\Support\Monthly\MonthlySummaryRows;
use App\Support\Monthly\MonthlySummaryDataProvider;
use App\Support\Monthly\MonthlySummaryExcelReportGenerator;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as Reader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

$package = dirname(__DIR__);
$staged = in_array('--staged', $argv, true);
$project = $staged ? getcwd() : $package;
if (! is_file($project.'/vendor/autoload.php') || ! is_file($project.'/artisan')) {
    throw new RuntimeException('Run from the NORA project directory with Composer dependencies installed.');
}
$loader = require $project.'/vendor/autoload.php';
if ($staged) {
    $map = [];
    foreach ([ExcelReportGenerator::class, MonthlyExcelReportGenerator::class, WeeklyQuantityStream::class] as $class) {
        $path = '/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
        if (! is_file($package.$path) || ! is_file($project.$path)) {
            throw new RuntimeException('Missing package or project file '.$path);
        }
        $map[$class] = $package.$path;
    }
    $loader->addClassMap($map);
    foreach ($map as $class => $source) {
        if (realpath((new ReflectionClass($class))->getFileName()) !== realpath($source)) {
            throw new RuntimeException('Unexpected class source '.$class);
        }
    }
    echo "V7 staged check, project files unchanged\n";
}

function compactWeekly(array $records): array
{
    $reader = new WeeklyRowReader;
    $keys = $rowKeys = [];
    try {
        foreach ($records as $i => $row) {
            $header = [$row['CarModelId'], $row['CarModelName'], $row['ProductNo'], $row['SnapshotVersionId'],
                $row['ProductId'], $row['SourceCarName'], $row['CvCode'], $row['Family'], $row['SnapshotDate'],
                $row['Classification'], $row['ReviewReason'], $row['ActualUntilDate']];
            $token = json_encode($header, JSON_THROW_ON_ERROR);
            if (! isset($keys[$token])) {
                $keys[$token] = count($keys) + 1;
                $reader->add([$keys[$token], ...$header]);
            }
            $rowKeys[$i] = $keys[$token];
        }
        foreach ($records as $i => $row) {
            $key = $rowKeys[$i];
            $payload = implode('|', [$row['EntryKind'], $row['OrderDetailId'], $row['EtdPort'],
                $row['OriginalQty'], $row['OriginalCum'], $row['SrIssueDate'], $row['ActualVarianceDetailId'], $row['ActualEtdPort']]);
            $data = $reader->expand($key.'|'.$payload.'|'.($row['SrNumber'] === null ? '0' : '1'.$row['SrNumber'])) + array_intersect_key($row,
                array_flip(['CarMakerId', 'CarMakerName', 'ReportStartDate']));
            foreach ($row as $name => $value) {
                if (! array_key_exists($name, $data) || $data[$name] !== $value) {
                    throw new RuntimeException("Weekly row $i mismatch in $name");
                }
            }
            $records[$i] = $data + ['_weeklyKey' => $key];
        }

        return $records;
    } finally {
        $reader->close();
    }
}

function checkWeeklyReader(): void
{
    $reader = new WeeklyRowReader;
    try {
        foreach ([1 => '007', 2 => '009'] as $key => $cv) {
            $reader->add([$key, 1, 'ELF', '0001', 3, 4, 'A', $cv, null, '2026-11-02', 'BASELINE', null, null]);
        }
        foreach ([null, '', '0', '01 ', 'x|y|z', str_repeat('1', 100)] as $sr) {
            $row = $reader->expand('1|'.implode('|', [2, null, null, null, null, null, null, null, $sr === null ? '0' : '1'.$sr]));
            if ($row['SrNumber'] !== $sr || $row['OriginalQty'] !== null || $row['EntryKind'] !== 2) {
                throw new RuntimeException('Weekly SR mismatch.');
            }
        }
        foreach ([1, 2, 1] as $key) {
            $row = $reader->expand($key.'|0|89||0.000|999999999999999.999||91|2026-11-23|1000|日本');
            if ($reader->key() !== $key || $row['CvCode'] !== ($key === 1 ? '007' : '009') || $row['SrNumber'] !== '000|日本'
                || $row['OriginalQty'] !== '0.000' || $row['OriginalCum'] !== '999999999999999.999'
                || $row['SrIssueDate'] !== null || $row['EtdPort'] !== null
                || $row['ActualVarianceDetailId'] !== 91 || $row['ActualEtdPort'] !== '2026-11-23') {
                throw new RuntimeException('Weekly identity mismatch.');
            }
        }
    } finally {
        $reader->close();
    }
}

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
    $records = [];
    $versions = [
        ['SnapshotVersionId' => 1, 'SnapshotDate' => '2026-11-02', 'ActualUntilDate' => null],
        ['SnapshotVersionId' => 2, 'SnapshotDate' => '2026-11-09', 'ActualUntilDate' => '2026-11-09'],
    ];
    try {
        foreach ([1, 2] as $model) {
            for ($p = 0; $p < 24; $p++) {
                foreach ($versions as $v) {
                    $id = $v['SnapshotVersionId'];
                    for ($i = 27; $i >= 0; $i--) {
                        foreach (($p % 2 ? [0, 1] : [0]) as $lane) {
                            $row = $v + [
                                'CarMakerId' => 1, 'CarMakerName' => 'ISUZU', 'CarModelId' => $model,
                                'CarModelName' => 'Model '.$model, 'EntryKind' => 0, 'OrderDetailId' => 1,
                                'ReportStartDate' => '2026-11-01', 'EtdPort' => sprintf('2026-12-%02d', $i + 1),
                                'ActualVarianceDetailId' => null, 'ActualEtdPort' => null,
                                'ProductNo' => '000'.$p, 'SourceCarName' => 'A & B', 'Family' => match ($p) {
                                    1 => 'CAB & <Trim>', 2 => null, 3 => 'F_x0041_', 4 => ' A B ', default => 'CAB',
                                },
                                'CvCode' => $p === 7 ? null : '007', 'Classification' => $p % 3 ? 'COMPARABLE' : 'NEEDS_REVIEW', 'ReviewReason' => 'CHECK',
                                'SrNumber' => $p === 6 ? '000'.$lane : 'SR'.$lane, 'ProductId' => $p + 1,
                                'SrIssueDate' => sprintf('2026-11-%02d', $i + 1),
                                'OriginalQty' => match ($i) {
                                    0 => null, 1 => '0', 2 => '-1.2500', 3 => $p === 5 ? '1234567890123456' : '5',
                                    default => (string) ($p + $i + $id + $lane),
                                },
                                'OriginalCum' => $p === 8 ? null : (string) ($i + 3 * $id),
                            ];
                            $records[] = $row;
                        }
                    }
                }
            }
        }
        $firstOnly = in_array($type, ['NEW_PRODUCT', 'NEW_ORDER'], true);
        if ($firstOnly) {
            $records = array_values(array_filter($records, static fn (array $row): bool =>
                $type === 'NEW_PRODUCT' ? $row['SrIssueDate'] >= '2026-11-09' : $row['SnapshotVersionId'] === 2));
        }
        $spoolType = $firstOnly ? 'ORDER_VARIANCE' : $type;
        $spool = new ReflectionMethod($generator, 'spoolRows');
        if ($fast) {
            $ref = tmpfile();
            [$reference] = $spool->invoke($generator, array_chunk($records, 137), $spoolType, $ref, true, $firstOnly);
            $records = compactWeekly($records);
        }
        [$models] = $spool->invoke($generator, array_chunk($records, 137), $spoolType, $input, $fast, $firstOnly);
        unset($records);
        if ($fast) {
            try {
                $history = new ReflectionMethod($generator, 'historicalRows');
                $fingerprint = static function ($file) use ($history, $generator): string {
                    rewind($file);
                    $hash = hash_init('sha256');
                    foreach ($history->invoke($generator, $file) as $row) {
                        hash_update($hash, serialize($row));
                    }

                    return hash_final($hash);
                };
                if ($reference !== $models || fstat($ref)['size'] <= fstat($input)['size']
                    || $fingerprint($ref) !== $fingerprint($input)) {
                    throw new RuntimeException('Weekly spool mismatch '.$type);
                }
                echo "$type full/compact spool PASS\n";
            } finally {
                fclose($ref);
            }
        }
        rewind($input);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $start = hrtime(true);
        $write->invoke($generator, $book, $input, $models, $firstOnly ? 'ORDER' : $type, $stream, ! $firstOnly);
        if ($fast && ($firstOnly ? $stream->completeRowCount() !== 0 : $stream->completeRowCount() < 1)) {
            throw new RuntimeException('Unexpected full row path '.$type);
        }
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

function buildMonthly(string $file, bool $fast): array
{
    $generator = new MonthlyExcelReportGenerator(new MonthlyReportDataProvider);
    $stream = $fast ? new WeeklyQuantityStream(dirname($file)) : null;
    (new ReflectionProperty($generator, 'memoryLimit'))->setValue($generator, ini_parse_quantity((string) ini_get('memory_limit')));
    (new ReflectionProperty($generator, 'quantities'))->setValue($generator, $stream);
    $book = new Spreadsheet;
    $book->removeSheetByIndex(0);
    $data = ['snapshots' => [], 'monthly_summary' => [], 'monthly_variance_analysis' => [], 'monthly_order_details' => []];
    try {
        foreach ([1, 2] as $model) {
            $base = ['customer_id' => 1, 'customer_name' => 'ISUZU', 'model_type_id' => $model, 'model_type' => 'Lane '.$model];
            $versions = [];
            foreach ([1, 2] as $version) {
                $id = $model * 10 + $version;
                $date = '2026-11-0'.$version;
                $snapshot = $base + ['snapshot_version_id' => $id, 'snapshot_date' => $date,
                    'actual_until_date' => $version === 2 ? '2026-11-08' : null, 'coverage_status' => 'VERIFIED_COMPLETE'];
                $data['snapshots'][] = $versions[] = $snapshot;
                foreach ([11, 12] as $month) {
                    for ($p = 1; $p <= 14; $p++) {
                        for ($i = 23; $i >= 1; $i--) {
                            $sr = sprintf('2026-%02d-%02d', $month, $i);
                            $qty = match ($i) {
                                3 => null, 4 => '-2.125', 5 => '0',
                                default => (string) ($p + $i + $version),
                            };
                            $data['monthly_order_details'][] = [1, 'ISUZU', $model, 'Lane '.$model, $id, $date,
                                2026, $month, intdiv($i - 1, 7) + 1, '00-'.$p, $p === 5 ? null : 'CAB', 1, $p === 4 && $version === 2 ? '008' : '007', $p === 3 ? 'AMBIGUOUS' : 'STRICT',
                                $sr, $sr, $qty, $i === 3 ? null : (string) ($p * $i), null,
                                $i === 3 ? 'QTY_MISSING' : 'COMPARABLE', 'A & B', $p];
                        }
                    }
                }
            }
            foreach ([11, 12] as $month) {
                $data['monthly_summary'][] = $base + ['year' => 2026, 'month' => $month,
                    'source_snapshots' => $versions, 'snapshot_totals' => $versions];
            }
        }
        gc_collect_cycles();
        memory_reset_peak_usage();
        $start = hrtime(true);
        $method = new ReflectionMethod($generator, 'writeMonthlyWorkbook');
        $method->invokeArgs($generator, [$book, &$data]);
        $diffRows = (new ReflectionProperty($generator, 'diffStreamRows'))->getValue($generator);
        $merged = (new ReflectionProperty($generator, 'mergedRows'))->getValue($generator);
        if ($fast && defined(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet::class.'::MERGE_CELL_CONTENT_HIDE') && $merged === 0) {
            throw new RuntimeException('Monthly merged identities were not exercised.');
        }
        if ($fast && $diffRows === 0) {
            throw new RuntimeException('Monthly variance stream was not exercised.');
        }
        if ($data['monthly_order_details'] !== []) {
            throw new RuntimeException('Unconsumed Monthly details.');
        }
        $book->setActiveSheetIndex(0);
        $stream?->rememberStyles($book);
        (new Xlsx($book))->save($file);
        $stream?->merge($file, $book);

        return [round((hrtime(true) - $start) / 1e6), $stream?->count() ?? 0, round(memory_get_peak_usage(true) / 1048576, 1)];
    } finally {
        $stream?->clear();
        $book->disconnectWorksheets();
    }
}

function checkRows(string $file): void
{
    $zip = new ZipArchive;
    if ($zip->open($file) !== true) {
        throw new RuntimeException('Cannot open test workbook.');
    }
    try {
        for ($n = 1; ($xml = $zip->getFromName('xl/worksheets/sheet'.$n.'.xml')) !== false; $n++) {
            $doc = new DOMDocument;
            if (! $doc->loadXML($xml, LIBXML_NONET)) {
                throw new RuntimeException('Invalid worksheet XML.');
            }
            $lastRow = 0;
            foreach ($doc->getElementsByTagName('row') as $node) {
                $row = (int) $node->getAttribute('r');
                if ($row <= $lastRow) {
                    throw new RuntimeException('Repeated or misplaced Excel row '.$row);
                }
                $lastRow = $row;
                $lastCol = 0;
                foreach ($node->getElementsByTagName('c') as $cell) {
                    [$col, $line] = Coordinate::coordinateFromString($cell->getAttribute('r'));
                    $index = Coordinate::columnIndexFromString($col);
                    if ($index <= $lastCol || (int) $line !== $row) {
                        throw new RuntimeException('Repeated or misplaced Excel cell '.$cell->getAttribute('r'));
                    }
                    $lastCol = $index;
                }
            }
        }
    } finally {
        $zip->close();
    }
}

function exportFingerprint(string $file): string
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
                $type = $cell->getDataType();
                if ($type === 'inlineStr') {
                    $type = 's';
                }
                hash_update($hash, serialize([$address, $type, (string) $cell->getValue(), $style->getHashCode()]));
            }
        }

        return hash_final($hash);
    } finally {
        $book->disconnectWorksheets();
    }
}

function checkSummary(bool $cv, string $file): void
{
    $months = ['2026-11', '2026-12', '2027-01'];
    $timeline = $totals = [];
    foreach ([202611, 202611, 202612, 202701] as $i => $cycle) {
        $base = ['ModelId' => 8, 'CarModelName' => 'ELF', 'VersionId' => $i + 1,
            'SnapshotDate' => ['2026-11-02', '2026-11-09', '2026-12-07', '2027-01-04'][$i],
            'CycleWeek' => $i === 1 ? 2 : 1, 'HorizonStart' => $cycle];
        $timeline[] = (object) $base;
        foreach ([0, 1, 2] as $n) {
            foreach ($months as $month) {
                $period = (int) str_replace('-', '', $month);
                if ($period < $cycle) {
                    continue;
                }
                $totals[] = (object) ($base + [
                    'Family' => $cv ? 'CAB' : 'CAB'.$n, 'CvState' => $n,
                    'CvId' => $n === 1 ? 5 : null, 'CvCode' => $n === 1 ? '007' : null,
                    'TimeChartYear' => intdiv($period, 100), 'TimeChartMonth' => $period % 100,
                    'KnownDetails' => $i === 1 ? 1 : 2, 'TotalDetails' => 2,
                    'Qty' => $i === 3 && $n === 2 ? null : (string) (10 * $i + $n),
                ]);
            }
        }
    }
    $groups = MonthlySummaryRows::assemble(array_reverse($timeline), $totals, $months, $cv);
    if (count($groups) !== 3) {
        throw new RuntimeException('Summary group count mismatch.');
    }
    foreach ($groups as $group) {
        if ($group['diff_rows'] !== ['2026-11' => [0, 1], '2026-12' => [1, 2], '2027-01' => [2, 3]]
            || (float) $group['diff']['2026-11'][0] !== 10.0) {
            throw new RuntimeException('Summary cycle mismatch.');
        }
    }
    $generator = new MonthlySummaryExcelReportGenerator(new MonthlySummaryDataProvider);
    $data = ['months' => $months, 'with_cv' => $cv, 'groups' => $groups];
    $book = new Spreadsheet;
    try {
        $generator->writeWorkbook($book, $data);
        (new Xlsx($book))->save($file);
    } finally {
        $book->disconnectWorksheets();
    }
    $result = (new Reader)->load($file);
    try {
        $sheet = $result->getActiveSheet();
        $notes = $sheet->getComments();
        foreach ($groups as $i => $group) {
            $reference = new Spreadsheet;
            try {
                $generator->writeWorkbook($reference, ['groups' => [$group]] + $data);
                $expected = $reference->getActiveSheet();
                $offset = $i * (count($group['rows']) + 7);
                if ($cv && (string) $sheet->getCell('C'.($offset + 2))->getValue() !== ['N/A (tanpa CV)', '007', 'N/A (CV ganda)'][$i]) {
                    throw new RuntimeException('Summary CV label mismatch.');
                }
                foreach ($expected->getComments() as $address => $comment) {
                    [$letter, $r] = Coordinate::coordinateFromString($address);
                    $target = $letter.($offset + (int) $r);
                    if (! isset($notes[$target]) || $notes[$target]->getText()->getPlainText() !== $comment->getText()->getPlainText()) {
                        throw new RuntimeException('Summary note mismatch '.$target);
                    }
                }
                $single = $file.'.single.xlsx';
                try {
                    (new Xlsx($reference))->save($single);
                    $loaded = (new Reader)->load($single);
                    $expected = $loaded->getActiveSheet();
                    foreach ($expected->getCoordinates() as $address) {
                        [$letter, $r] = Coordinate::coordinateFromString($address);
                        $target = $letter.($offset + (int) $r);
                        $a = $expected->getCell($address);
                        $b = $sheet->getCell($target);
                        if ($a->getValue() !== $b->getValue() || $a->getDataType() !== $b->getDataType()
                            || $loaded->getCellXfByIndex($a->getXfIndex())->getHashCode() !== $result->getCellXfByIndex($b->getXfIndex())->getHashCode()) {
                            throw new RuntimeException('Summary cell mismatch '.$target);
                        }
                    }
                } finally {
                    if (isset($loaded)) {
                        $loaded->disconnectWorksheets();
                        unset($loaded);
                    }
                    if (is_file($single)) {
                        unlink($single);
                    }
                }
            } finally {
                $reference->disconnectWorksheets();
            }
        }
    } finally {
        $result->disconnectWorksheets();
    }
    echo ($cv ? 'MONTHLY_SUMMARY Family + CV' : 'MONTHLY_SUMMARY Family')." PASS\n";
}

function checkSummaryQuery(): void
{
    $connection = new SqlServerConnection(static function () {
        throw new RuntimeException('This test must not open a database connection.');
    });
    DB::swap($connection);
    try {
        $provider = new MonthlySummaryDataProvider;
        $method = new ReflectionMethod($provider, 'totals');
        foreach (['family', 'family_cv'] as $mode) {
            foreach ([5, 1010] as $count) {
                $filters = ['customer_ids' => [4], 'families' => ['CAB'], 'cv_ids' => $mode === 'family' ? [] : [9],
                    'report_type' => 'MONTHLY_SUMMARY', 'summary_grouping' => $mode];
                $query = $method->invoke($provider, $filters, [1, 2], range(1, $count), [3, 4]);
                $sql = strtolower($query->toSql());
                $cv = $mode === 'family_cv';
                $shape = $cv
                    ? ! str_contains($sql, 'union all') && str_contains($sql, 'left join') && str_contains($sql, 'sum(month_slots.periodcount)')
                    : str_contains($sql, 'union all') && str_contains($sql, 'product_counts.productcount * period_counts.periodcount');
                if (! $shape || substr_count($sql, 'snapshotorderdetails') !== 1
                    || substr_count($sql, 'cvmappings') !== (int) ($mode === 'family_cv')
                    || substr_count($sql, '?') !== count($query->getBindings())) {
                    throw new RuntimeException('Monthly Summary SQL mismatch '.$mode);
                }
            }
        }
    } finally {
        DB::clearResolvedInstance('db');
    }
}

checkSummaryQuery();
echo "V7 Monthly Summary SQL structure PASS (no database execution)\n";
foreach ([
    ['0', '1', '0'], ['1', '3', '0.333333333333'], ['-2', '3', '-0.666666666667'],
    ['1', '2000000000000', '0.000000000001'], ['1', '-3000000000000', '0'],
    ['19999999999999', '20000000000000', '1'], ['1.250', '-0.500', '-2.5'],
    ['12345678901234567890', '12345678901234567890', '1'],
    ['999999999999999999', '922337203685477580', '1.084202172486'],
] as [$numerator, $denominator, $expected]) {
    if (ExcelReportNumbers::ratio($numerator, $denominator) !== $expected) {
        throw new RuntimeException('Ratio regression '.$numerator.'/'.$denominator);
    }
}
echo "V7 ratio PASS\n";

$provider = new ExportDataProvider;
$query = (new ReflectionMethod($provider, 'weeklySql'))->invoke($provider);
if (substr_count($query, '?') !== 8 || str_contains($query, '#ExportEntries')
    || ! str_contains($query, 'INTO #ExportActual') || ! str_contains($query, 'AS WeeklyDetail') || ! str_contains($query, 'CONVERT(nvarchar(100), r.SrNumber)')
    || ! str_contains($query, 'FROM #WeeklySources ORDER BY WeeklyKey')
    || ! str_contains($query, 'r.SourceRowNumber, r.ProductId, r.EntryKind, r.EntryId')) {
    throw new RuntimeException('Weekly SQL shape mismatch.');
}
checkWeeklyReader();
foreach (['NEW_PRODUCT', 'NEW_ORDER'] as $type) {
    $sql = (new ReflectionMethod($provider, 'firstOccurrenceSql'))->invoke($provider, $query, $type, true);
    if (substr_count($sql, '?') !== 9 || ! str_contains($sql, 'INTO #FirstEvents')
        || ! str_contains($sql, 'DELETE x FROM #ExportSelected')
        || ! (strpos($sql, 'DELETE x FROM #ExportSelected') < strpos($sql, 'INTO #WeeklySources'))
        || str_contains($sql, 'e.SrIssueDate >= f.FirstSeen') !== ($type === 'NEW_PRODUCT')
        || str_contains($sql, 'INTO #FirstActivity') !== ($type === 'NEW_ORDER')) {
        throw new RuntimeException('First occurrence SQL mismatch '.$type);
    }
}
echo "V7 Weekly SQL structure PASS (no database execution)\n";

$directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nora-'.bin2hex(random_bytes(12));
if (! mkdir($directory, 0700)) {
    throw new RuntimeException('Temporary directory unavailable.');
}
$old = $directory.'/normal.xlsx';
$new = $directory.'/stream.xlsx';
try {
    checkSummary(false, $new);
    checkSummary(true, $new);
    foreach (['ORDER', 'ORDER_VARIANCE', 'NEW_PRODUCT', 'NEW_ORDER', 'MONTHLY'] as $type) {
        [$before, , $oldPeak] = $type === 'MONTHLY' ? buildMonthly($old, false) : buildWeekly($old, $type, false);
        [$after, $cells, $newPeak] = $type === 'MONTHLY' ? buildMonthly($new, true) : buildWeekly($new, $type, true);
        checkRows($new);
        if ($cells < 1 || exportFingerprint($old) !== exportFingerprint($new)) {
            throw new RuntimeException('Excel workbook mismatch '.$type);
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

echo "V7 checks PASS (no database execution)\n";
