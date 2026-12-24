<?php

// Read-only dashboard calculation audit. No queue, export or data changes.
use App\Models\User;
use App\Support\Dashboard\DashboardRead;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$actor = User::query()->findOrFail((int) ($argv[1] ?? 1));
$mode = $argv[2] ?? '';
$reader = $app->make(DashboardRead::class);
if ($mode === 'monthly' && isset($argv[3])) {
    $data = $reader->monthly($actor, isset($argv[4]) ? (int) $argv[4] : null,
        isset($argv[5]) ? (int) $argv[5] : null, $argv[3]);
} elseif ($mode === 'weekly' && isset($argv[3], $argv[4])) {
    $data = $reader->weekly(isset($argv[5]) ? (int) $argv[5] : null,
        isset($argv[6]) ? (int) $argv[6] : null, $argv[3], $argv[4]);
} else {
    fwrite(STDERR, "Usage: php tests/DashboardWeeklyTrendChangeAudit.php USER_ID monthly YYYY-MM [MAKER] [LANE]\n"
        ."   or: php tests/DashboardWeeklyTrendChangeAudit.php USER_ID weekly YYYY-MM-DD YYYY-MM-DD [MAKER] [LANE]\n");
    exit(2);
}


$history = $data['order_trend'];
$points = $data['week_over_week'];
$valid = count($history) === count($points);
$priorTrend = $mode === 'monthly' ? ($data['previous_week_outside_filter'] ?? null) : null;
if ($mode === 'weekly' && $history !== []) {
    $priorStart = (new DateTimeImmutable($history[0]['date']))->modify('-7 days');
    $priorData = $reader->weekly(isset($argv[5]) ? (int) $argv[5] : null,
        isset($argv[6]) ? (int) $argv[6] : null,
        $priorStart->format('Y-m-d'), $priorStart->modify('+6 days')->format('Y-m-d'));
    $priorTrend = $priorData['order_trend'][0] ?? null;
}
foreach ($points as $i => $point) {
    $row = $history[$i];
    $prior = $i === 0 ? $priorTrend : $history[$i - 1];
    $adjacent = $prior !== null && ($mode === 'monthly'
        ? (isset($prior['time_chart_week'])
            ? (int) $row['time_chart_week'] === (int) $prior['time_chart_week'] + 1
            : (int) $row['time_chart_week'] === 1 && ($prior['week'] ?? false) === true
                && (new DateTimeImmutable($prior['date']))->modify('monday this week')->modify('+7 days')->format('Y-m-d')
                    === (new DateTimeImmutable($row['date']))->modify('monday this week')->format('Y-m-d'))
        : (new DateTimeImmutable($prior['date']))->modify('+7 days')->format('Y-m-d') === $row['date']);
    $old = $adjacent ? $prior['qty'] : null;
    $current = $row['qty'];
    $delta = $old === null || $current === null ? null :
        \App\Support\Monthly\MonthlyDecimal::subtract($current, $old);
    $rate = $delta === null || \App\Support\Exports\ExcelReportNumbers::zero($old) ? null :
        \App\Support\Exports\ExcelReportNumbers::ratio($delta, $old);
    $valid = $valid && $point['date'] === $row['date']
        && $point['previous_qty'] === $old && $point['current_qty'] === $current
        && $point['variance'] === $delta && $point['rate'] === $rate
        && ($point['sr_dates'] ?? []) === ($row['sr_dates'] ?? [])
        && ($point['etd_dates'] ?? []) === ($row['etd_dates'] ?? []);
}
// For Weekly, verify the reference dates do not depend on the filter.
$latestSourceMatches = null;
$completeTrendMatchesKpi = null;
if ($mode === 'weekly') {
    $versions = (new ReflectionMethod(DashboardRead::class, 'versions'))->invoke(
        $reader, isset($argv[5]) ? (int) $argv[5] : null, isset($argv[6]) ? (int) $argv[6] : null);
    $expected = $versions->join('dbo.CarMakers as c', 'c.Id', '=', 'v.CarMakerId')
        ->orderByDesc('s.SnapshotDate')->orderByDesc('v.Id')
        ->get(['v.Id', 'v.CarMakerId', 's.SnapshotDate', 'c.CarMakerName'])
        ->unique('CarMakerId')
        ->mapWithKeys(static fn ($row): array => [$row->CarMakerName => substr((string) $row->SnapshotDate, 0, 10)])->all();
    $actual = array_column($data['comparison_sources'], 'current', 'carmaker');
    ksort($expected);
    ksort($actual);
    $latestSourceMatches = $expected === $actual;
    $valid = $valid && $latestSourceMatches;
    $complete = $history !== [] && ! in_array(null, array_column($history, 'qty'), true);
    if ($complete) {
        $sum = '0';
        foreach ($history as $row) {
            $sum = \App\Support\Monthly\MonthlyDecimal::add($sum, $row['qty']);
        }
        $completeTrendMatchesKpi = $data['total_qty'] !== null
            && \App\Support\Monthly\MonthlyDecimal::compare($sum, $data['total_qty']) === 0;
    } else {
        $completeTrendMatchesKpi = $data['total_qty'] === null;
    }
    $valid = $valid && $completeTrendMatchesKpi;
}
$expectedFirstVariance = $mode === 'monthly' ? ($argv[6] ?? null) : ($argv[7] ?? null);
$firstVarianceMatches = $expectedFirstVariance === null ? null
    : isset($points[0]['variance']) && \App\Support\Monthly\MonthlyDecimal::compare($points[0]['variance'], $expectedFirstVariance) === 0;
$valid = $valid && $firstVarianceMatches !== false;
echo json_encode([
    'mode' => $mode, 'total_qty' => $data['total_qty'],
    'period_comparison' => $data['period_comparison'],
    'reference_sources' => $data['comparison_sources'],
    'latest_sources_match' => $latestSourceMatches,
    'complete_trend_matches_kpi' => $completeTrendMatchesKpi,
    'order_trend' => $history,
    'previous_week_outside_filter' => $priorTrend,
    'week_over_week' => $points,
    'first_variance_matches_expected' => $firstVarianceMatches,
    'status' => $valid ? 'PASS' : 'FAIL',
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
exit($valid ? 0 : 1);
