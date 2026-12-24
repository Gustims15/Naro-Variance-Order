<?php

use App\Enums\Permission;
use App\Models\User;
use App\Support\Dashboard\DashboardRead;
use App\Support\Variance\VarianceLock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (count($argv) !== 6 || ! ctype_digit($argv[1]) || ! ctype_digit($argv[4]) || ! ctype_digit($argv[5])) {
    fwrite(STDERR, "Usage: php tests/DashboardForecastQueryAudit.php USER_ID START END MAKER_ID LANE_ID\n");
    exit(2);
}
[$script, $user, $start, $end, $maker, $lane] = $argv;
foreach ([$start, $end] as $date) {
    if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
        || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
        throw new InvalidArgumentException('Invalid date.');
    }
}
if ($start > $end || ! CarbonImmutable::parse($start)->isMonday()) {
    throw new InvalidArgumentException('Use an ordered date range starting on Monday.');
}
$actor = User::query()->findOrFail((int) $user);
Gate::forUser($actor)->authorize(Permission::ViewDashboard->value);
$maker = (int) $maker;
$lane = (int) $lane;
$reader = app(DashboardRead::class);

$result = DB::transaction(static function () use ($reader, $maker, $lane, $start, $end): array {
    VarianceLock::acquire($maker);
    $versions = new ReflectionMethod($reader, 'versions');
    $matched = new ReflectionMethod($reader, 'matchedOrderQuery');
    $available = $reader->periods($maker, $lane);
    $ids = [];
    // Same historical active-version selection as DashboardRead::weekly.
    for ($date = CarbonImmutable::parse($start); $date->toDateString() <= $end; $date = $date->addWeek()) {
        $week = $date->toDateString();
        if (! in_array($week, $available, true)) {
            continue;
        }
        $weekEnd = min($end, $date->addDays(6)->toDateString());
        $id = $versions->invoke($reader, $maker, $lane)
            ->where('s.SnapshotDate', '>=', $week)
            ->where('s.SnapshotDate', '<', CarbonImmutable::parse($weekEnd)->addDay()->toDateString())
            ->orderByDesc('s.SnapshotDate')->orderByDesc('v.Id')->value('v.Id');
        if ($id !== null) {
            $ids[] = (int) $id;
        }
    }
    if ($ids === []) {
        throw new RuntimeException('No selected active snapshot versions.');
    }
    $base = $matched->invoke($reader, array_values(array_unique($ids)))
        ->whereColumn('ap.SrIssueDate', '<=', 'v.ActualUntilDate')
        ->where('w.CarModelId', $lane)->whereBetween('ap.SrIssueDate', [$start, $end]);
    // The new bounds are redundant only for correct current-engine persisted dates.
    $mismatch = (clone $base)->whereColumn('d.SrIssueDate', '<>', 'ap.SrIssueDate')->exists();

    $run = static function (Builder $query): array {
        $started = hrtime(true);
        $rows = $query->select('v.CarMakerId', 'w.CarModelId', 'v.Id', 's.SnapshotDate', 'ap.SrIssueDate')
            ->selectRaw('MIN(prior.Id) AS PreviousVersionId')
            ->selectRaw('SUM(actual.OriginalQty) AS ActualQty, SUM(forecast.OriginalQty) AS ForecastQty')
            ->groupBy('v.CarMakerId', 'w.CarModelId', 'v.Id', 's.SnapshotDate', 'ap.SrIssueDate')
            ->orderBy('s.SnapshotDate')->orderBy('v.Id')->get();
        $elapsed = (hrtime(true) - $started) / 1e6;
        $normalized = $rows->map(static fn ($row): array => (array) $row)->all();
        // Compare the full grouped rows independent of unspecified tie ordering.
        usort($normalized, static fn (array $a, array $b): int => strcmp(
            json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));

        return ['elapsed_ms' => round($elapsed, 2), 'rows' => count($normalized),
            'sha256' => hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR))];
    };
    $candidate = (clone $base)->whereBetween('d.SrIssueDate', [$start, $end])
        ->whereColumn('d.SrIssueDate', '<=', 'v.ActualUntilDate')
        ->whereColumn('d.SrIssueDate', '>', 'prior.ActualUntilDate');

    // Alternate order to reduce bias from the SQL Server buffer cache.
    $old = $new = [];
    $old[] = $run(clone $base);
    $new[] = $run(clone $candidate);
    $new[] = $run(clone $candidate);
    $old[] = $run(clone $base);
    $hashes = array_unique(array_column([...$old, ...$new], 'sha256'));
    $passed = ! $mismatch && $old[0]['rows'] > 0 && count($hashes) === 1;

    return [
        'scope' => compact('maker', 'lane', 'start', 'end'),
        'version_count' => count(array_unique($ids)),
        'persisted_sr_date_mismatch' => $mismatch,
        'original' => $old, 'candidate' => $new,
        'original_mean_ms' => round(array_sum(array_column($old, 'elapsed_ms')) / count($old), 2),
        'candidate_mean_ms' => round(array_sum(array_column($new, 'elapsed_ms')) / count($new), 2),
        'peak_allocated_mib' => round(memory_get_peak_usage(true) / 1048576, 2),
        'status' => $passed ? 'PASS' : 'FAIL',
    ];
});
echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
exit($result['status'] === 'PASS' ? 0 : 1);
