<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = DB::connection();
if ($db->getDatabaseName() !== 'Nora_ppc' || (int) $db->getConfig('port') !== 14333) {
    throw new RuntimeException('Unexpected target.');
}
if ($db->table('dbo.jobs')->where('queue', 'export')->whereNotNull('reserved_at')->where('reserved_at', '>', time() - 420)->exists()) {
    throw new RuntimeException('Export is active. Run later.');
}
$directory = dirname(__DIR__).'/storage/app/private/export-benchmark';
$request = $db->table('dbo.ExportRequests')->where('Id', (int) ($argv[1] ?? 1))->first();
$manifest = json_decode($request->SourceReferences, true, flags: JSON_THROW_ON_ERROR);
$cvs = $models = $products = [];
$file = fopen($directory.'/reference.jsonl', 'rb');
while (($line = fgets($file)) !== false) {
    $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    if ($row['CvId'] !== null) {
        $cvs[(int) $row['CvId']] = true;
    }
    $models[(int) $row['CarModelId']] = true;
    $products[$row['ProductNo']] = true;
}
$cvs = array_keys($cvs);
$models = array_keys($models);
$products = array_keys($products);
$lastSnapshot = max(array_column($manifest['Snapshots'], 'SnapshotDate'));
$cases = [
    'one_cv' => ['mode' => 'cv', 'cv_ids' => array_slice($cvs, 0, 1)],
    'multiple_cv' => ['mode' => 'cv', 'cv_ids' => array_slice($cvs, 0, 2)],
    'all_cv' => ['mode' => 'cv', 'cv_ids' => $cvs],
    'model' => ['mode' => 'all', 'model_ids' => array_slice($models, 0, 1)],
    'products' => ['mode' => 'products', 'product_nos' => array_slice($products, 0, 2)],
    'missing_product' => ['mode' => 'products', 'product_nos' => ['__NO_EXISTING_PRODUCT__']],
    'last_snapshot_preserves_first_actual' => ['mode' => 'all', 'start' => $lastSnapshot],
];
$expected = [];
foreach ($cases as $name => $case) {
    $expected[$name] = ['count' => 0, 'hash' => hash_init('sha256')];
}
rewind($file);
while (($line = fgets($file)) !== false) {
    $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    foreach ($cases as $name => $case) {
        if (($case['mode'] === 'cv' && ! in_array((int) $row['CvId'], $case['cv_ids'], true))
            || (isset($case['model_ids']) && ! in_array((int) $row['CarModelId'], $case['model_ids'], true))
            || (isset($case['product_nos']) && ! in_array($row['ProductNo'], $case['product_nos'], true))
            || (isset($case['start']) && $row['SnapshotDate'] < $case['start'])) {
            continue;
        }
        $expected[$name]['count']++;
        hash_update($expected[$name]['hash'], $line);
    }
}
fclose($file);
$provider = new ExportDataProvider;
$method = new ReflectionMethod($provider, 'materializedBatches');
$initialOptions = $db->scalar('SELECT @@OPTIONS');
$result = [];
foreach ($cases as $name => $case) {
    $snapshots = $manifest['Snapshots'];
    if (isset($case['start'])) {
        foreach ($snapshots as &$snapshot) {
            $snapshot['IsOutput'] = $snapshot['SnapshotDate'] >= $case['start'];
        }
        unset($snapshot);
    }
    $bindings = [json_encode($snapshots), (int) $request->CarMakerId, json_encode($case['model_ids'] ?? []),
        json_encode($case['product_nos'] ?? []), $case['mode'], json_encode($case['cv_ids'] ?? [])];
    $hash = hash_init('sha256');
    $count = 0;
    foreach ($method->invoke($provider, $bindings, 500) as $rows) {
        foreach ($rows as $row) {
            $row->CarMakerId = (int) $request->CarMakerId;
            $row->CarMakerName = $manifest['CustomerName'];
            $values = (array) $row;
            ksort($values);
            hash_update($hash, json_encode($values, JSON_THROW_ON_ERROR)."\n");
            $count++;
        }
    }
    $equal = $count === $expected[$name]['count'] && hash_final($hash) === hash_final($expected[$name]['hash']);
    $clean = $db->scalar("SELECT OBJECT_ID('tempdb..#ExportResult')") === null;
    $optionsUnchanged = $db->scalar('SELECT @@OPTIONS') === $initialOptions;
    $result[$name] = ['status' => $equal && $clean && $optionsUnchanged ? 'PASS' : 'FAIL', 'rows' => $count,
        'temporary_tables_released' => $clean, 'session_options_unchanged' => $optionsUnchanged];
    echo json_encode([$name => $result[$name]]), PHP_EOL;
    if (! $equal || ! $clean || ! $optionsUnchanged) {
        exit(1);
    }
}
file_put_contents($directory.'/data-regression.json', json_encode($result, JSON_PRETTY_PRINT));
