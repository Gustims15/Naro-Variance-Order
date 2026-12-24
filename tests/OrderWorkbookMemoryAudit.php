<?php

use App\Enums\Permission;
use App\Models\User;
use App\Support\Imports\OrderWorkbookReader;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (count($argv) !== 3 || ! ctype_digit($argv[1]) || ! ctype_digit($argv[2])) {
    fwrite(STDERR, "Usage: php tests/OrderWorkbookMemoryAudit.php USER_ID IMPORT_BATCH_ID\n");
    exit(2);
}
$actor = User::query()->findOrFail((int) $argv[1]);
Gate::forUser($actor)->authorize(Permission::ImportOrders->value);
$batch = DB::table('dbo.ImportBatches')->where('Id', (int) $argv[2])
    ->where('UserId', $actor->Id)->first(['FilePath', 'SnapshotDate']);
if ($batch === null || $batch->SnapshotDate === null) {
    throw new RuntimeException('Import batch not available for this user.');
}
$path = Storage::disk('local')->path($batch->FilePath);
if (! is_file($path) || ! is_readable($path)) {
    throw new RuntimeException('Original staged workbook not available.');
}
$reader = app(OrderWorkbookReader::class);
gc_collect_cycles();
memory_reset_peak_usage();
$initial = memory_get_usage(true);
$started = hrtime(true);
$data = $reader->read($path, substr((string) $batch->SnapshotDate, 0, 10));
$elapsed = (hrtime(true) - $started) / 1e6;
$peak = memory_get_peak_usage(true);
$usedPeak = memory_get_peak_usage(false);
$products = 0;
$details = 0;
foreach ($data['sheets'] as $sheet) {
    $products += count($sheet['products']);
    foreach ($sheet['products'] as $product) {
        $details += count($product['details']);
    }
}
$errors = count(array_filter($data['issues'], static fn (array $issue): bool => $issue['Severity'] === 'ERROR'));
$summary = [
    'batch_id' => (int) $argv[2],
    'memory_limit' => ini_get('memory_limit'),
    'elapsed_ms' => round($elapsed, 2),
    'initial_allocated_mib' => round($initial / 1048576, 2),
    'peak_allocated_mib' => round($peak / 1048576, 2),
    'peak_used_mib' => round($usedPeak / 1048576, 2),
    'worksheets' => count($data['sheets']),
    'products' => $products,
    'details' => $details,
    'errors' => $errors,
    'issues' => count($data['issues']),
    'result_sha256' => hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
];
unset($data, $sheet, $product);
gc_collect_cycles();
// Metadata after measurement; never log imported row values or worksheet names.
$format = IOFactory::identify($path, [IOFactory::READER_XLSX, IOFactory::READER_XLS]);
$info = IOFactory::createReader($format)->listWorksheetInfo($path);
$summary['format'] = $format;
$summary['worksheet_areas'] = array_map(static fn (array $sheet): int => $sheet['totalRows'] * $sheet['totalColumns'], $info);
$summary['status'] = 'COMPLETED';
echo json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
