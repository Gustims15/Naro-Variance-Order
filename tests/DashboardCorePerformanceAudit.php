<?php

use App\Enums\Permission;
use App\Models\User;
use App\Support\Dashboard\DashboardRead;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Read-only service audit, independent of HTTP dashboard cache.
// Keep the same data and filters for both measurements.
if (count($argv) !== 6
    || ! ctype_digit($argv[1]) || ! ctype_digit($argv[4]) || ! ctype_digit($argv[5])
    || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $argv[2])
    || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $argv[3])
    || ! checkdate((int) substr($argv[2], 5, 2), (int) substr($argv[2], 8, 2), (int) substr($argv[2], 0, 4))
    || ! checkdate((int) substr($argv[3], 5, 2), (int) substr($argv[3], 8, 2), (int) substr($argv[3], 0, 4))
    || $argv[2] > $argv[3]) {
    fwrite(STDERR, "Usage: php tests/DashboardCorePerformanceAudit.php USER_ID START END MAKER_ID LANE_ID\n");
    exit(2);
}

$actor = User::query()->findOrFail((int) $argv[1]);
Gate::forUser($actor)->authorize(Permission::ViewDashboard->value);
$start = $argv[2];
$end = $argv[3];
$maker = (int) $argv[4];
$lane = (int) $argv[5];

$groups = [];
$sqlCount = 0;
$sqlMs = 0.0;
$active = false;
DB::listen(static function (QueryExecuted $event) use (&$groups, &$sqlCount, &$sqlMs, &$active): void {
    if (! $active) {
        return;
    }
    $sqlCount++;
    $sqlMs += (float) $event->time;
    $origin = 'other';
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 65) as $frame) {
        if (($frame['class'] ?? '') === DashboardRead::class) {
            $origin = $frame['function'] ?? 'unknown';
            break;
        }
    }
    $groups[$origin] ??= ['count' => 0, 'sql_ms' => 0.0];
    $groups[$origin]['count']++;
    $groups[$origin]['sql_ms'] += (float) $event->time;
});
$reader = $app->make(DashboardRead::class);
gc_collect_cycles();
memory_reset_peak_usage();
$active = true;
$started = hrtime(true);
try {
    $response = $reader->weekly($maker, $lane, $start, $end);
} finally {
    $elapsed = (hrtime(true) - $started) / 1e6;
    $active = false;
}
$peak = memory_get_peak_usage(true);

// Sort named fields, but retain list order, null vs zero and numeric string types.
function canonicalize(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }
    if (! array_is_list($value)) {
        ksort($value, SORT_STRING);
    }
    foreach ($value as &$item) {
        $item = canonicalize($item);
    }
    unset($item);

    return $value;
}

ksort($groups);
foreach ($groups as &$group) {
    $group['sql_ms'] = round($group['sql_ms'], 2);
}
unset($group);
echo json_encode([
    'scope' => ['start' => $start, 'end' => $end, 'carmaker_id' => $maker, 'carlane_id' => $lane],
    'elapsed_ms' => round($elapsed, 2),
    'sql_queries' => $sqlCount,
    'sql_event_ms' => round($sqlMs, 2),
    'peak_allocated_mib' => round($peak / 1048576, 2),
    'query_groups' => $groups,
    'total_products' => $response['total_products'] ?? null,
    'total_qty' => $response['total_qty'] ?? null,
    'trend_points' => count($response['order_trend'] ?? []),
    'response_sha256' => hash('sha256', json_encode(canonicalize($response), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
    'status' => 'COMPLETED',
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
