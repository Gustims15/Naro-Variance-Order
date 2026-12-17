<?php

// Explicit opt-in, existing data only. No jobs, users, or application records are written.
// php -d memory_limit=384M tests/ExportPerformanceBenchmark.php <before|after|reference> <request-id> [render]
use App\Support\Exports\ExcelReportGenerator;
use App\Support\Exports\ExportDataProvider;
use App\Support\Exports\ExportFilter;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = $argv[1] ?? '';
if (! in_array($mode, ['before', 'after', 'reference'], true) || ! ctype_digit($argv[2] ?? '')) {
    throw new InvalidArgumentException('Supply before|after|reference and an existing request ID.');
}
$render = ($argv[3] ?? '') === 'render';
$db = DB::connection();
if ($db->getDatabaseName() !== 'Nora_ppc' || (int) $db->getConfig('port') !== 14333) {
    throw new RuntimeException('Unexpected benchmark target.');
}
if ($db->table('dbo.jobs')->where('queue', 'export')->whereNotNull('reserved_at')
    ->where('reserved_at', '>', time() - 420)->exists()) {
    throw new RuntimeException('An export reservation is active; leave it undisturbed and run later.');
}
$request = $db->table('dbo.ExportRequests')->where('Id', (int) $argv[2])->first();
if ($request === null) {
    throw new RuntimeException('Request not found.');
}
$manifest = json_decode($request->SourceReferences, true, flags: JSON_THROW_ON_ERROR);
$parameters = json_decode($request->FilterParameters, true, flags: JSON_THROW_ON_ERROR);
$filter = ExportFilter::fromArray($parameters);
$bindings = [json_encode($manifest['Snapshots']), (int) $request->CarMakerId,
    json_encode($filter->values['model_ids']), json_encode($filter->values['product_nos'] ?? []),
    $filter->values['mode'], json_encode($filter->values['cv_ids'] ?? [])];
$directory = dirname(__DIR__).'/storage/app/private/export-benchmark';
if (! is_dir($directory)) {
    mkdir($directory, 0700, true);
}
$fingerprint = hash('sha256', json_encode([$bindings, $parameters['ReportType']]));
$provider = new ExportDataProvider;
$pdo = $db->getPdo();
$metrics = fn () => (array) $db->selectOne('SELECT cpu_time, logical_reads, reads, writes FROM sys.dm_exec_sessions WHERE session_id = @@SPID');
$initial = $metrics();
$started = microtime(true);
$queries = 0;
$count = 0;
$hash = hash_init('sha256');
$rowFile = fopen($directory.'/'.$mode.'.jsonl', 'wb');
$spool = null;
$book = null;
$error = null;
$deadline = $started + 300;
$source = function () use ($mode, $provider, $bindings, $pdo, &$queries, $deadline): Generator {
    if ($mode === 'after') {
        $queries++;
        yield from (new ReflectionMethod($provider, 'materializedBatches'))->invoke($provider, $bindings, 500);

        return;
    }
    $sql = file_get_contents(__DIR__.'/Fixtures/export-provider-before.sql');
    if ($mode === 'reference') {
        // Same relational projection, without pagination: a full-output semantic oracle, not the baseline benchmark.
        $sql = preg_replace('/,\s*CursorPosition AS \(.*?\),\s*Identities AS/s', ', Identities AS', $sql);
        $sql = str_replace('SELECT TOP (?) r.*', 'SELECT r.*', $sql);
        $sql = preg_replace('/\nWHERE NOT EXISTS \(SELECT 1 FROM CursorPosition\).*?\nORDER BY r\./s', "\nORDER BY r.", $sql);
    }
    $cursor = null;
    do {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Benchmark reached the existing 300-second export deadline.');
        }
        $values = $mode === 'reference' ? $bindings : [...$bindings, json_encode($cursor ?? []), 500];
        $statement = $pdo->prepare($sql, [PDO::SQLSRV_ATTR_QUERY_TIMEOUT => max(1, (int) ($deadline - microtime(true)))]);
        foreach ($values as $i => $value) {
            $statement->bindValue($i + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $queries++;
        $statement->execute();
        $rows = [];
        $pageCount = 0;
        try {
            while ($row = $statement->fetch(PDO::FETCH_OBJ)) {
                $last = $row;
                $rows[] = $row;
                $pageCount++;
                if (count($rows) === 500) {
                    yield $rows;
                    $rows = [];
                }
            }
            if ($rows !== []) {
                yield $rows;
            }
        } finally {
            $statement->closeCursor();
        }
        if ($pageCount > 0) {
            $cursor = array_intersect_key((array) $last, array_flip([
                'CarModelId', 'ProductNo', 'SnapshotDate', 'SnapshotVersionId', 'ProductId', 'EntryKind', 'EntryId',
            ]));
        }
    } while ($mode === 'before' && $pageCount === 500);
};
$observed = function () use ($source, &$count, $hash, $request, $manifest, $rowFile, $deadline): Generator {
    foreach ($source() as $rows) {
        foreach ($rows as $row) {
            $row->CarMakerId = (int) $request->CarMakerId;
            $row->CarMakerName = $manifest['CustomerName'];
            $values = (array) $row;
            ksort($values);
            $line = json_encode($values, JSON_THROW_ON_ERROR)."\n";
            hash_update($hash, $line);
            fwrite($rowFile, $line);
            $count++;
        }
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Benchmark reached the existing 300-second export deadline.');
        }
        yield $rows;
    }
};
memory_reset_peak_usage();
try {
    if ($render) {
        $generator = new ExcelReportGenerator($provider);
        $spool = tmpfile();
        [$models, $carmaker] = (new ReflectionMethod($generator, 'spoolRows'))->invoke($generator, $observed(), $parameters['ReportType'], $spool);
        (new ReflectionMethod($generator, 'capacity'))->invoke($generator, $models);
        rewind($spool);
        $book = new Spreadsheet;
        $book->removeSheetByIndex(0);
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
        $title = $parameters['ReportType'] === ExcelReportGenerator::ORDER ? 'Rekap Order' : 'Rekap Order + Variance';
        $book->getProperties()->setCreator('NORA-PPC')->setTitle($title);
        (new ReflectionMethod($generator, 'write'))->invoke($generator, $book, $spool, $models, $carmaker, $title, $parameters['ReportType']);
        $book->setActiveSheetIndex(0);
        (new ReflectionMethod($generator, 'memoryGuard'))->invoke($generator);
        $writer = new Xlsx($book);
        $writer->setPreCalculateFormulas(false);
        $writer->save($directory.'/'.$mode.'.xlsx');
    } else {
        foreach ($observed() as $rows) { /* Fully consume the stream. */
        }
    }
} catch (Throwable $exception) {
    $error = get_class($exception).': '.$exception->getMessage();
    file_put_contents($directory.'/'.$mode.'-error.txt', $exception->getTraceAsString());
} finally {
    fclose($rowFile);
    if (is_resource($spool)) {
        fclose($spool);
    }
    $book?->disconnectWorksheets();
}
$elapsed = microtime(true) - $started;
$final = $metrics();
$result = ['mode' => $mode, 'render' => $render, 'input_sha256' => $fingerprint, 'seconds' => round($elapsed, 3),
    'sql_cpu_ms' => (int) $final['cpu_time'] - (int) $initial['cpu_time'],
    'logical_reads' => (int) $final['logical_reads'] - (int) $initial['logical_reads'],
    'peak_php_mib' => round(memory_get_peak_usage(true) / 1048576, 2),
    'provider_queries' => $queries, 'rows' => $count, 'rows_sha256' => hash_final($hash), 'error' => $error];
file_put_contents($directory.'/'.$mode.($render ? '-render' : '-rows').'.json', json_encode($result, JSON_PRETTY_PRINT));
echo json_encode($result, JSON_PRETTY_PRINT), PHP_EOL;
exit($error === null ? 0 : 1);
