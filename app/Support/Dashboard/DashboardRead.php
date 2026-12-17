<?php

namespace App\Support\Dashboard;

use App\Models\CarMaker;
use App\Models\User;
use App\Support\Monthly\MonthlyDecimal;
use App\Support\Monthly\MonthlyReportDataProvider;
use App\Support\Exports\ExcelReportNumbers;
use App\Support\Variance\VarianceLock;
use App\Support\Variance\VarianceScheduling;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class DashboardRead
{
    private function versions(?int $carmaker, ?int $model): Builder
    {
        $query = DB::table('dbo.SnapshotVersions as v')
            ->join('dbo.Snapshots as s', 's.Id', '=', 'v.SnapshotId')
            ->join('dbo.ImportBatches as b', 'b.Id', '=', 'v.ImportBatchId')
            ->where('v.IsActive', true)->where('v.IsDeleted', false)
            ->where('b.IsDeleted', false)->where('b.Status', 'COMPLETED')
            ->whereIn('v.CarMakerId', CarMaker::query()->availableForReporting()->select('Id'));

        if ($carmaker !== null) {
            $query->where('v.CarMakerId', $carmaker);
        }
        if ($model !== null) {
            $query->whereExists(function (Builder $worksheets) use ($model): void {
                $worksheets->selectRaw('1')->from('dbo.SnapshotWorksheets as w')
                    ->whereColumn('w.SnapshotVersionId', 'v.Id')->where('w.CarModelId', $model);
            });
        }

        return $query;
    }

    public function periods(?int $carmaker, ?int $model): array
    {
        return $this->versions($carmaker, $model)
            ->distinct()->orderByDesc('s.SnapshotDate')->pluck('s.SnapshotDate')
            ->map(static fn ($date): string => CarbonImmutable::parse($date)->startOfWeek(CarbonImmutable::MONDAY)->toDateString())
            ->unique()->values()->all();
    }

    public function summary(?int $carmaker, ?int $model, ?string $week): array
    {
        return $this->readSummary($carmaker, $model, $week);
    }

    // Legacy single-snapshot audit keeps its original horizon.
    // Weekly dashboard passes an explicit inclusive SR and snapshot date range.
    private function readSummary(?int $carmaker, ?int $model, ?string $week, ?array $scope = null): array
    {
        $periods = $this->periods($carmaker, $model);
        $week ??= $periods[0] ?? null;
        $empty = [
            'periods' => $periods, 'week' => $week,
            'snapshot_count' => 0, 'ready_count' => 0,
            'total_products' => null, 'total_qty' => null,
            'net_variance' => null, 'variance_rate' => null,
            'unavailable_qty_products' => 0,
            'distribution' => [], 'trend' => [], 'models' => [],
            'excluded_results' => 0, 'comparison_sources' => [], 'version_ids' => [],
        ];
        if ($week === null || ($scope === null && ! in_array($week, $periods, true))) {
            return $empty;
        }

        $start = $scope[0] ?? $week;
        $end = $scope !== null ? CarbonImmutable::parse($scope[1])->addDay()->toDateString()
            : CarbonImmutable::parse($week)->addWeek()->toDateString();
        $range = $this->versions($carmaker, $model)
            ->where('s.SnapshotDate', '>=', $start)
            ->where('s.SnapshotDate', '<', $end);
        $carmakerIds = (clone $range)->distinct()->orderBy('v.CarMakerId')->pluck('v.CarMakerId')
            ->map(static fn ($id): int => (int) $id)->all();

        if ($carmakerIds === []) {
            return $empty;
        }

        return DB::transaction(function () use ($range, $carmakerIds, $model, $empty, $scope): array {
            foreach ($carmakerIds as $id) {
                VarianceLock::acquire($id);
            }

            $versions = (clone $range)->whereIntegerInRaw('v.CarMakerId', $carmakerIds)
                ->join('dbo.CarMakers as c', 'c.Id', '=', 'v.CarMakerId')
                ->orderByDesc('s.SnapshotDate')->orderByDesc('v.Id')
                ->get(['v.Id', 'v.CarMakerId', 'v.ActualUntilDate', 's.SnapshotDate', 'c.CarMakerName'])
                ->unique('CarMakerId')->values();
            if ($versions->isEmpty()) {
                return $empty;
            }
            $versionIds = $versions->pluck('Id')->map(static fn ($id): int => (int) $id)->all();

            $qty = $this->orderTotals($versionIds, $model, $scope);
            $total = $qty->first(static fn ($row): bool => (int) $row->IsTotal === 1);
            $models = $qty->filter(static fn ($row): bool => (int) $row->IsTotal === 0)
                ->map(static fn ($row): array => [
                    'name' => $row->CarMakerName.' / '.$row->ModelName, 'products' => (int) $row->Products,
                    'qty' => $row->Qty === null ? null : (string) $row->Qty,
                    'share' => null,
                ])->values()->all();

            $totalQty = isset($total->Qty) ? (string) $total->Qty : null;
            if ($totalQty !== null && ! ExcelReportNumbers::zero($totalQty)
                && ! str_starts_with($totalQty, '-')
                && collect($models)->every(static fn (array $m): bool =>
                    $m['qty'] !== null && (! str_starts_with($m['qty'], '-') || ExcelReportNumbers::zero($m['qty'])))) {
                foreach ($models as &$row) {
                    $row['share'] = ExcelReportNumbers::ratio($row['qty'], $totalQty);
                }
                unset($row);
            }

            $runs = DB::table('dbo.VarianceRuns as run')
                ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'run.LatestVersionId')
                ->leftJoin('dbo.SnapshotVersions as prior', 'prior.Id', '=', 'run.PreviousVersionId')
                ->leftJoin('dbo.Snapshots as priorSnapshot', 'priorSnapshot.Id', '=', 'prior.SnapshotId')
                ->whereIntegerInRaw('run.LatestVersionId', $versionIds)
                ->where('run.IsCurrent', true)->where('run.Status', 'COMPLETED')
                ->where('run.AlgorithmVersion', VarianceScheduling::ALGORITHM)
                ->whereColumn('run.ActualUntilDate', 'v.ActualUntilDate')
                ->get(['run.Id', 'run.LatestVersionId', 'priorSnapshot.SnapshotDate as PreviousDate']);
            $runIds = $runs->pluck('Id')->map(static fn ($id): int => (int) $id)->all();
            $runsByVersion = $runs->keyBy('LatestVersionId');
            $comparisonSources = $versions->map(static function ($version) use ($runsByVersion): array {
                $run = $runsByVersion->get($version->Id);

                return [
                    'carmaker' => $version->CarMakerName,
                    'current' => substr((string) $version->SnapshotDate, 0, 10),
                    'previous' => $run?->PreviousDate === null ? null : substr((string) $run->PreviousDate, 0, 10),
                    'ready' => $run !== null,
                ];
            })->values()->all();

            $distribution = [];
            $trend = [];
            $net = $rate = null;
            $excluded = 0;

            if ($runIds !== [] && count($runIds) === count($versionIds)) {
                $results = $this->results($runIds, $model);
                $distribution = (clone $results)->select('r.Classification')
                    ->selectRaw('COUNT_BIG(*) AS Products')->groupBy('r.Classification')->get()
                    ->mapWithKeys(static fn ($row): array => [$row->Classification => (int) $row->Products])->all();

                $excluded = array_sum(array_intersect_key($distribution, array_flip(['BASELINE', 'RETAIN', 'NEEDS_REVIEW'])));
                $compared = $this->comparison($results, $scope);
                $sum = $compared->first(static fn ($row): bool => (int) $row->IsTotal === 1);
                $trend = $compared->filter(static fn ($row): bool => (int) $row->IsTotal === 0)
                    ->map(static fn ($row): array => [
                        'date' => substr((string) $row->SrIssueDate, 0, 10),
                        'previous' => (string) $row->PreviousQty, 'current' => (string) $row->CurrentQty,
                        'variance' => (string) $row->Delta, 'compared' => (int) $row->Compared,
                        'variance_rate' => ExcelReportNumbers::zero((string) $row->PreviousQty) ? null
                            : ExcelReportNumbers::ratio((string) $row->Delta, (string) $row->PreviousQty),
                    ])->values()->all();

                if ($sum !== null && (int) $sum->Compared > 0) {
                    $net = (string) $sum->Delta;
                    $previous = (string) $sum->PreviousQty;
                    if (! ExcelReportNumbers::zero($previous)) {
                        $rate = ExcelReportNumbers::ratio($net, $previous);
                    }
                }
            }

            return [
                ...$empty,
                'snapshot_count' => count($versionIds), 'ready_count' => count($runIds),
                'total_products' => $scope !== null && (int) ($total->Products ?? 0) === 0
                    ? null : (int) ($total->Products ?? 0),
                'total_qty' => isset($total->Qty) ? (string) $total->Qty : null,
                'unavailable_qty_products' => (int) ($total->Unavailable ?? 0),
                'net_variance' => $net, 'variance_rate' => $rate,
                'distribution' => $distribution,
                'trend' => $trend, 'models' => $models, 'excluded_results' => $excluded,
                'comparison_sources' => $comparisonSources,
                'version_ids' => $versionIds,
            ];
        }, 3);
    }

    public function months(?int $carmaker, ?int $model): array
    {
        $query = $this->versions($carmaker, $model)
            ->join('dbo.SnapshotWorksheets as mw', 'mw.SnapshotVersionId', '=', 'v.Id')
            ->join('dbo.SnapshotPeriods as mp', 'mp.SnapshotWorksheetId', '=', 'mw.Id')
            ->whereBetween('mp.TimeChartMonth', [1, 12])->whereBetween('mp.TimeChartYear', [1900, 9999]);
        if ($model !== null) {
            $query->where('mw.CarModelId', $model);
        }

        return $query->distinct()->orderByDesc('mp.TimeChartYear')->orderByDesc('mp.TimeChartMonth')
            ->get(['mp.TimeChartYear', 'mp.TimeChartMonth'])
            ->map(static fn ($row): string => sprintf('%04d-%02d', $row->TimeChartYear, $row->TimeChartMonth))->all();
    }

    public function weekly(?int $carmaker, ?int $model, ?string $start, ?string $end): array
    {
        $carmakerIds = $this->versions($carmaker, $model)->distinct()->orderBy('v.CarMakerId')
            ->pluck('v.CarMakerId')->map(static fn ($id): int => (int) $id)->all();

        return DB::transaction(function () use ($carmakerIds, $carmaker, $model, $start, $end): array {
            foreach ($carmakerIds as $id) {
                VarianceLock::acquire($id);
            }
            $weeks = $this->periods($carmaker, $model);
            if ($start === null && $weeks !== []) {
                $last = $weeks[0];
                $start = max(end($weeks), CarbonImmutable::parse($last)->subWeeks(3)->toDateString());
                $end = CarbonImmutable::parse($last)->addDays(6)->toDateString();
            }
            $selected = $start === null ? [] : array_values(array_filter(array_reverse($weeks),
                static fn (string $week): bool => $week >= $start && $week <= $end));
            $history = $variance = $ids = [];
            $latest = null;
            if ($start !== null && $selected !== []) {
                // One latest active snapshot per carmaker within the selected range.
                // Do not add the totals of repeated snapshot versions.
                $latest = $this->readSummary($carmaker, $model, end($selected), [$start, $end]);
            }
            if ($start !== null) {
                for ($date = CarbonImmutable::parse($start); $date->toDateString() <= $end; $date = $date->addWeek()) {
                    $week = $date->toDateString();
                    $weekEnd = min($end, $date->addDays(6)->toDateString());
                    $row = ! in_array($week, $selected, true) ? null
                        : ($week === $start && $weekEnd === $end ? $latest
                            : $this->readSummary($carmaker, $model, $week, [$week, $weekEnd]));
                    $history[] = ['date' => $week, 'week' => true, 'qty' => $row['total_qty'] ?? null, 'snapshots' => $row['snapshot_count'] ?? 0];
                    $variance[] = ['date' => $week, 'week' => true, 'variance' => $row['net_variance'] ?? null,
                        'rate' => $row['variance_rate'] ?? null];
                    $ids = array_merge($ids, $row['version_ids'] ?? []);
                }
            }
            if ($latest === null) {
                $latest = [
                    'periods' => $weeks, 'week' => $start,
                    'snapshot_count' => 0, 'ready_count' => 0, 'total_products' => null, 'total_qty' => null,
                    'net_variance' => null, 'variance_rate' => null, 'distribution' => [], 'comparison_sources' => [],
                    'excluded_results' => 0, 'unavailable_qty_products' => 0,
                ];
            }
            unset($latest['trend'], $latest['models'], $latest['version_ids']);

            return [...$latest, 'mode' => 'weekly', 'start' => $start, 'end' => $end,
                'order_trend' => $history, 'order_variance' => $variance,
                'actual_forecast' => $this->actualForecast($ids, $model, $start, $end, null)];
        }, 3);
    }

    public function monthly(User $actor, ?int $carmaker, ?int $model, string $month): array
    {
        $carmakers = $this->versions($carmaker, $model)->distinct()->pluck('v.CarMakerId')
            ->map(static fn ($id): int => (int) $id)->all();

        $empty = ['mode' => 'monthly', 'month' => $month, 'snapshot_count' => 0, 'ready_count' => 0,
            'total_products' => null, 'total_qty' => null, 'net_variance' => null, 'variance_rate' => null,
            'distribution' => [], 'order_trend' => [], 'order_variance' => [], 'actual_forecast' => [],
            'qty_basis' => 'unavailable', 'comparable_qty' => null, 'comparable_qty_products' => 0,
            'comparison_sources' => [], 'excluded_results' => 0, 'unavailable_qty_products' => 0];
        if ($carmakers === [] || ! in_array($month, $this->months($carmaker, $model), true)) {
            return $empty;
        }

        return DB::transaction(function () use ($actor, $carmakers, $model, $month, $empty): array {
            sort($carmakers);
            foreach ($carmakers as $id) {
                VarianceLock::acquire($id);
            }
            $report = app(MonthlyReportDataProvider::class)->aggregateDashboard($actor, $carmakers, $model, $month);
            $summaries = $report['monthly_summary'];
            $endpoints = $comparable = $distribution = $dates = [];
            $products = $ready = 0;
            $net = $initial = $comparableQty = '0';
            foreach ($summaries as $row) {
                $scope = $row['customer_id'].':'.$row['model_type_id'];
                $products += $row['total_products'];
                $ready += (int) $row['comparison_available'];
                $endpoints[$scope] = $row['latest_snapshot_version_id'];
            }
            foreach ($report['monthly_variance_analysis'] as $row) {
                $status = $row['comparison_status'];
                $key = json_encode([$row['customer_id'], $row['model_type_id'], $row['product_no']], JSON_THROW_ON_ERROR);
                if ($status === 'COMPARABLE') {
                    $comparable[$key] = true;
                    $net = MonthlyDecimal::add($net, $row['variance_qty']);
                    $initial = MonthlyDecimal::add($initial, $row['initial_qty']);
                    $comparableQty = MonthlyDecimal::add($comparableQty, $row['latest_qty']);
                    $sign = MonthlyDecimal::compare($row['variance_qty'], '0');
                    $status = $sign > 0 ? 'INCREASED' : ($sign < 0 ? 'DECREASED' : 'UNCHANGED');
                }
                $distribution[$status] = ($distribution[$status] ?? 0) + 1;
            }
            $trend = $delta = $old = $missing = [];
            foreach ($report['monthly_breakdown'] as $row) {
                $scope = $row['customer_id'].':'.$row['model_type_id'];
                if ($row['week'] === null || ($endpoints[$scope] ?? null) !== $row['snapshot_version_id']) {
                    continue;
                }
                $w = $row['week'];
                $trend[$w] ??= '0';
                if ($row['qty'] === null) {
                    $missing[$w] = true;
                } else {
                    $trend[$w] = MonthlyDecimal::add($trend[$w], $row['qty']);
                }
            }
            $comparableTrend = [];
            $snapshotIds = [];
            foreach ($report['snapshots'] as $snapshot) {
                if ($snapshot['coverage'] !== []) {
                    $snapshotIds[$snapshot['snapshot_version_id']] = true;
                }
            }
            foreach ($report['monthly_order_details'] as $row) {
                if ($row[8] === null || $row[14] === null) {
                    continue;
                }
                $w = $row[8];
                $dates[$w][$row[14]] = true;
                $scope = $row[0].':'.$row[2];
                $key = json_encode([$row[0], $row[2], $row[9]], JSON_THROW_ON_ERROR);
                if (($endpoints[$scope] ?? null) !== $row[4] || ! isset($comparable[$key]) || $row[19] !== 'COMPARABLE' || $row[18] === null) {
                    continue;
                }
                $comparableTrend[$w] = MonthlyDecimal::add($comparableTrend[$w] ?? '0', $row[16]);
                $delta[$w] = MonthlyDecimal::add($delta[$w] ?? '0', $row[18]);
                $old[$w] = MonthlyDecimal::add($old[$w] ?? '0', MonthlyDecimal::subtract($row[16], $row[18]));
            }
            unset($report);
            ksort($dates);
            $history = $variance = [];
            $total = '0';
            $endpointsComplete = $endpoints !== [] && ! in_array(null, $endpoints, true);
            $totalKnown = $dates !== [] && $endpointsComplete;
            foreach ($dates as $w => $srDates) {
                $date = min(array_keys($srDates));
                $qty = isset($missing[$w]) ? null : ($trend[$w] ?? null);
                // Monthly totals only when all scopes have verified endpoint coverage.
                if (! $endpointsComplete) {
                    $qty = null;
                }
                $history[] = ['date' => $date, 'label' => 'W'.$w, 'time_chart_week' => $w, 'qty' => $qty];
                $variance[] = ['date' => $date, 'label' => 'W'.$w, 'variance' => $delta[$w] ?? null,
                    'rate' => ! isset($old[$w]) || ExcelReportNumbers::zero($old[$w]) ? null : ExcelReportNumbers::ratio($delta[$w], $old[$w])];
                if ($qty === null) {
                    $totalKnown = false;
                } else {
                    $total = MonthlyDecimal::add($total, $qty);
                }
            }

            // If a complete total is unavailable, use the same comparable cohort
            // as the Monthly variance. Keep the complete total null, not a partial total.
            // Reconcile the detail subtotal against the product-level endpoint quantities.
            $comparableTrendTotal = '0';
            foreach ($comparableTrend as $qty) {
                $comparableTrendTotal = MonthlyDecimal::add($comparableTrendTotal, $qty);
            }
            $useComparable = ! $totalKnown && $comparable !== [] && $comparableTrend !== []
                && MonthlyDecimal::compare($comparableTrendTotal, $comparableQty) === 0;
            if ($useComparable) {
                foreach ($history as &$point) {
                    $point['qty'] = $comparableTrend[$point['time_chart_week']] ?? null;
                }
                unset($point);
            }

            return [...$empty, 'snapshot_count' => count($summaries), 'ready_count' => $ready,
                'total_products' => $summaries === [] ? null : $products,
                'total_qty' => $totalKnown ? $total : null,
                'qty_basis' => $totalKnown ? 'complete' : ($useComparable ? 'comparable' : 'unavailable'),
                'comparable_qty' => $useComparable ? $comparableQty : null,
                'comparable_qty_products' => count($comparable),
                'net_variance' => $comparable !== [] ? $net : null,
                'variance_rate' => $comparable !== [] && ! ExcelReportNumbers::zero($initial) ? ExcelReportNumbers::ratio($net, $initial) : null,
                'distribution' => $distribution, 'order_trend' => $history, 'order_variance' => $variance,
                'excluded_results' => array_sum($distribution) - count($comparable),
                'actual_forecast' => $this->actualForecast(array_keys($snapshotIds), $model, null, null, $month)];
        }, 3);
    }

    // Prefer persisted matched order details where forecast became actual.
    // Never use Cum, future order as actual, or a missing comparator as zero.
    private function actualForecast(array $versionIds, ?int $model, ?string $start, ?string $end, ?string $month): array
    {
        if ($versionIds === []) {
            return [];
        }
        $query = DB::table('dbo.VarianceRuns as run')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'run.LatestVersionId')
            ->join('dbo.SnapshotVersions as prior', 'prior.Id', '=', 'run.PreviousVersionId')
            ->join('dbo.ImportBatches as pb', 'pb.Id', '=', 'prior.ImportBatchId')
            ->join('dbo.Snapshots as s', 's.Id', '=', 'v.SnapshotId')
            ->join('dbo.VarianceResults as r', 'r.VarianceRunId', '=', 'run.Id')
            ->join('dbo.VarianceDetails as d', 'd.VarianceResultId', '=', 'r.Id')
            ->join('dbo.SnapshotOrderDetails as actual', 'actual.Id', '=', 'd.LatestOrderDetailId')
            ->join('dbo.SnapshotOrderDetails as forecast', 'forecast.Id', '=', 'd.PreviousOrderDetailId')
            ->join('dbo.SnapshotPeriods as ap', 'ap.Id', '=', 'actual.SnapshotPeriodId')
            ->join('dbo.SnapshotPeriods as fp', 'fp.Id', '=', 'forecast.SnapshotPeriodId')
            ->join('dbo.SnapshotWorksheets as w', 'w.Id', '=', 'actual.SnapshotWorksheetId')
            ->whereIntegerInRaw('run.LatestVersionId', $versionIds)
            ->where('run.IsCurrent', true)->where('run.Status', 'COMPLETED')
            ->where('run.AlgorithmVersion', VarianceScheduling::ALGORITHM)
            ->whereColumn('run.ActualUntilDate', 'v.ActualUntilDate')
            ->where('prior.IsActive', true)->where('prior.IsDeleted', false)
            ->where('pb.Status', 'COMPLETED')->where('pb.IsDeleted', false)
            ->whereNotIn('r.Classification', ['BASELINE', 'RETAIN', 'NEEDS_REVIEW', 'NEW_ORDER'])
            ->whereNotNull('d.VarianceQty')->whereNotNull('actual.OriginalQty')->whereNotNull('forecast.OriginalQty')
            ->whereColumn('ap.SrIssueDate', 'fp.SrIssueDate')
            ->whereColumn('ap.SrIssueDate', '<=', 'v.ActualUntilDate')
            ->whereColumn('fp.SrIssueDate', '>', 'prior.ActualUntilDate');
        if ($model !== null) {
            $query->where('w.CarModelId', $model);
        }
        if ($month !== null) {
            [$year, $number] = array_map(intval(...), explode('-', $month));
            $query->where('ap.TimeChartYear', $year)->where('ap.TimeChartMonth', $number)
                ->where('fp.TimeChartYear', $year)->where('fp.TimeChartMonth', $number);
        } else {
            $query->whereBetween('ap.SrIssueDate', [$start, $end]);
        }
        $rows = $query->select('v.CarMakerId', 'w.CarModelId', 'v.Id', 's.SnapshotDate', 'ap.SrIssueDate')
            ->selectRaw('SUM(actual.OriginalQty) AS ActualQty, SUM(forecast.OriginalQty) AS ForecastQty, COUNT_BIG(*) AS Compared')
            ->groupBy('v.CarMakerId', 'w.CarModelId', 'v.Id', 's.SnapshotDate', 'ap.SrIssueDate')
            ->orderBy('s.SnapshotDate')->orderBy('v.Id')->get();
        $dates = DB::table('dbo.SnapshotPeriods as p')
            ->join('dbo.SnapshotWorksheets as w', 'w.Id', '=', 'p.SnapshotWorksheetId')
            ->whereIntegerInRaw('w.SnapshotVersionId', $versionIds)->whereNotNull('p.SrIssueDate');
        if ($model !== null) {
            $dates->where('w.CarModelId', $model);
        }
        if ($month !== null) {
            $dates->where('p.TimeChartYear', $year)->where('p.TimeChartMonth', $number);
        } else {
            $dates->whereBetween('p.SrIssueDate', [$start, $end]);
        }
        $seen = $result = [];
        $emptyPoint = ['actual' => null, 'forecast' => null, 'compared' => 0,
            'basis' => 'unavailable', 'actual_count' => 0, 'forecast_count' => 0];
        foreach ($dates->distinct()->pluck('p.SrIssueDate') as $date) {
            $date = substr((string) $date, 0, 10);
            $result[$date] = ['date' => $date, ...$emptyPoint];
        }
        foreach ($rows as $row) {
            $date = substr((string) $row->SrIssueDate, 0, 10);
            $key = $row->CarMakerId.':'.$row->CarModelId.':'.$date;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[$date] ??= ['date' => $date, ...$emptyPoint];
            foreach (['actual' => 'ActualQty', 'forecast' => 'ForecastQty'] as $field => $column) {
                $result[$date][$field] = MonthlyDecimal::add($result[$date][$field] ?? '0', (string) $row->$column);
            }
            $result[$date]['compared'] += (int) $row->Compared;
            $result[$date]['actual_count'] += (int) $row->Compared;
            $result[$date]['forecast_count'] += (int) $row->Compared;
            $result[$date]['basis'] = 'paired';
        }
        // Retain the verified paired cohort unchanged. For dates without any
        // pair, show independent observations, never treat them as a comparison.
        $unpairedDates = array_keys(array_filter($result, static fn (array $row): bool => $row['compared'] === 0));
        if ($unpairedDates !== []) {
            foreach ($this->unpairedOrderObservations($versionIds, $model, $unpairedDates, $month) as $date => $observation) {
                $result[$date] = array_replace($result[$date], $observation);
            }
        }
        ksort($result);

        return array_values($result);
    }

    /**
     * Read at most one actual and one forecast observation per carmaker/model/SR date.
     * Actual: first available actual snapshot. Forecast: last available forecast snapshot.
     * No sums across snapshot versions; ambiguous or missing product quantities are omitted.
     */
    private function unpairedOrderObservations(array $versionIds, ?int $model, array $dates, ?string $month): array
    {
        // Load canonical identity once, without joining historical order details.
        $canonical = DB::query()->fromSub($this->canonicalProducts($versionIds, $model), 'c')
            ->join('dbo.SnapshotProducts as sp', 'sp.Id', '=', 'c.ProductId')
            ->get(['c.ProductId', 'c.Copies', 'sp.SnapshotWorksheetId']);
        $products = [];
        foreach ($canonical as $product) {
            $products[(int) $product->SnapshotWorksheetId][(int) $product->ProductId] = (int) $product->Copies;
        }
        unset($canonical);

        // Pick observation snapshots from the small period metadata set first.
        $periods = DB::table('dbo.SnapshotPeriods as p')
            ->join('dbo.SnapshotWorksheets as w', 'w.Id', '=', 'p.SnapshotWorksheetId')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'w.SnapshotVersionId')
            ->join('dbo.Snapshots as s', 's.Id', '=', 'v.SnapshotId')
            ->whereIntegerInRaw('w.SnapshotVersionId', $versionIds)
            ->whereNotNull('v.ActualUntilDate')
            ->whereIn('p.SrIssueDate', $dates);
        if ($model !== null) {
            $periods->where('w.CarModelId', $model);
        }
        if ($month !== null) {
            [$year, $number] = array_map(intval(...), explode('-', $month));
            $periods->where('p.TimeChartYear', $year)->where('p.TimeChartMonth', $number);
        }
        $candidates = [];
        foreach ($periods->orderBy('s.SnapshotDate')->orderBy('v.Id')->get([
            'p.Id', 'p.SnapshotWorksheetId', 'p.SrIssueDate', 'w.CarModelId',
            'v.Id as VersionId', 'v.CarMakerId', 'v.ActualUntilDate',
        ]) as $period) {
            $worksheetId = (int) $period->SnapshotWorksheetId;
            if (! isset($products[$worksheetId])) {
                continue;
            }
            $date = substr((string) $period->SrIssueDate, 0, 10);
            $field = $date <= substr((string) $period->ActualUntilDate, 0, 10) ? 'actual' : 'forecast';
            $key = $period->CarMakerId.':'.$period->CarModelId.':'.$date;
            $versionId = (int) $period->VersionId;
            $candidates[$key][$versionId] ??= ['date' => $date, 'field' => $field, 'periods' => []];
            $candidates[$key][$versionId]['periods'][$worksheetId][] = (int) $period->Id;
        }

        $observations = $selectedPeriods = [];
        foreach ($candidates as $versions) {
            $selected = [];
            // In insertion order (snapshot date, version ID): first actual,
            // latest preceding forecast. If never actual, latest forecast.
            foreach ($versions as $candidate) {
                $selected[$candidate['field']] = $candidate;
                if ($candidate['field'] === 'actual') {
                    break;
                }
            }
            foreach ($selected as $field => $candidate) {
                $date = $candidate['date'];
                $observations[$date] ??= ['actual' => null, 'forecast' => null, 'basis' => 'unavailable',
                    'actual_count' => 0, 'forecast_count' => 0, 'actual_expected' => 0, 'forecast_expected' => 0];
                foreach ($candidate['periods'] as $worksheetId => $periodIds) {
                    $observations[$date][$field.'_expected'] += count($products[$worksheetId]);
                    // Multiple SR columns in this worksheet are ambiguous.
                    if (count($periodIds) === 1) {
                        $selectedPeriods[$periodIds[0]] = [
                            'date' => $date, 'field' => $field, 'worksheet' => $worksheetId,
                        ];
                    }
                }
            }
        }

        // Aggregate only detail rows belonging to the selected period IDs.
        // The product/worksheet lookup preserves the previous duplicate and
        // missing-quantity checks without a product x period LEFT JOIN.
        if ($selectedPeriods !== []) {
            $details = DB::table('dbo.SnapshotOrderDetails')
                ->whereIntegerInRaw('SnapshotPeriodId', array_keys($selectedPeriods))
                ->select('SnapshotPeriodId', 'SnapshotProductId', 'SnapshotWorksheetId')
                ->selectRaw('COUNT_BIG(*) AS Copies, MIN(OriginalQty) AS Qty')
                ->groupBy('SnapshotPeriodId', 'SnapshotProductId', 'SnapshotWorksheetId');
            foreach ($details->cursor() as $detail) {
                $selected = $selectedPeriods[(int) $detail->SnapshotPeriodId];
                $worksheetId = (int) $detail->SnapshotWorksheetId;
                $productId = (int) $detail->SnapshotProductId;
                if ($selected['worksheet'] !== $worksheetId
                    || ($products[$worksheetId][$productId] ?? 0) !== 1
                    || (int) $detail->Copies !== 1 || $detail->Qty === null) {
                    continue;
                }
                $field = $selected['field'];
                $point = &$observations[$selected['date']];
                $point[$field] = MonthlyDecimal::add($point[$field] ?? '0', (string) $detail->Qty);
                $point[$field.'_count']++;
                $point['basis'] = 'independent';
                unset($point);
            }
        }

        return $observations;
    }

    private function canonicalProducts(array $versionIds, ?int $model): Builder
    {
        $canonical = DB::table('dbo.SnapshotProducts as p')
            ->join('dbo.SnapshotWorksheets as w', 'w.Id', '=', 'p.SnapshotWorksheetId')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'w.SnapshotVersionId')
            ->whereIntegerInRaw('w.SnapshotVersionId', $versionIds)
            ->whereNull('p.DuplicateOfProductId')
            ->select('v.CarMakerId', 'w.CarModelId')
            ->selectRaw('MIN(p.Id) AS ProductId, COUNT_BIG(*) AS Copies')
            ->groupBy('w.SnapshotVersionId', 'v.CarMakerId', 'w.CarModelId')
            ->groupByRaw('p.ProductNo COLLATE Latin1_General_100_BIN2_UTF8');

        if ($model !== null) {
            $canonical->where('w.CarModelId', $model);
        }

        return $canonical;
    }

    private function orderTotals(array $versionIds, ?int $model, ?array $scope = null): Collection
    {
        $perProduct = DB::query()->fromSub($this->canonicalProducts($versionIds, $model), 'p');
        if ($scope === null) {
            $perProduct->leftJoin('dbo.SnapshotOrderDetails as d', 'd.SnapshotProductId', '=', 'p.ProductId');
            $coverage = 'COUNT_BIG(d.Id) > 0';
        } else {
            $periods = DB::table('dbo.SnapshotPeriods as sp')
                ->join('dbo.SnapshotWorksheets as sw', 'sw.Id', '=', 'sp.SnapshotWorksheetId')
                ->whereIntegerInRaw('sw.SnapshotVersionId', $versionIds)
                ->whereBetween('sp.SrIssueDate', $scope);
            if ($model !== null) {
                $periods->where('sw.CarModelId', $model);
            }
            $expected = (clone $periods)->select('sp.SnapshotWorksheetId')
                ->selectRaw('COUNT_BIG(*) AS ExpectedPeriods')->groupBy('sp.SnapshotWorksheetId');
            $details = (clone $periods)->join('dbo.SnapshotOrderDetails as sd', 'sd.SnapshotPeriodId', '=', 'sp.Id')
                ->select('sd.Id', 'sd.SnapshotProductId', 'sd.OriginalQty');
            $perProduct->join('dbo.SnapshotProducts as source', 'source.Id', '=', 'p.ProductId')
                ->joinSub($expected, 'coverage', 'coverage.SnapshotWorksheetId', '=', 'source.SnapshotWorksheetId')
                ->leftJoinSub($details, 'd', 'd.SnapshotProductId', '=', 'p.ProductId')
                ->groupBy('coverage.ExpectedPeriods');
            $coverage = 'COUNT_BIG(d.Id) = coverage.ExpectedPeriods';
        }
        $perProduct->select('p.CarMakerId', 'p.CarModelId', 'p.ProductId')
            ->selectRaw('CASE WHEN p.Copies = 1 AND '.$coverage.'
                AND COUNT_BIG(d.Id) = COUNT_BIG(d.OriginalQty)
                THEN SUM(d.OriginalQty) END AS Qty')
            ->groupBy('p.CarMakerId', 'p.CarModelId', 'p.ProductId', 'p.Copies');

        return DB::query()->fromSub($perProduct, 'p')
            ->join('dbo.CarModels as m', 'm.Id', '=', 'p.CarModelId')
            ->join('dbo.CarMakers as c', 'c.Id', '=', 'p.CarMakerId')
            ->selectRaw('c.CarMakerName, m.Id AS ModelId, m.CarModelName AS ModelName, GROUPING(m.Id) AS IsTotal,
                COUNT_BIG(*) AS Products, COUNT_BIG(*) - COUNT_BIG(p.Qty) AS Unavailable,
                CASE WHEN COUNT_BIG(*) = COUNT_BIG(p.Qty) THEN SUM(p.Qty) END AS Qty')
            ->groupByRaw('GROUPING SETS ((c.Id, c.CarMakerName, m.Id, m.CarModelName), ())')
            ->orderBy('c.CarMakerName')->orderBy('m.CarModelName')->get();
    }

    private function results(array $runIds, ?int $model): Builder
    {
        $query = DB::table('dbo.VarianceResults as r')
            ->join('dbo.SnapshotProducts as p', 'p.Id', '=', DB::raw('COALESCE(r.LatestProductId, r.PreviousProductId)'))
            ->join('dbo.SnapshotWorksheets as w', 'w.Id', '=', 'p.SnapshotWorksheetId')
            ->whereIntegerInRaw('r.VarianceRunId', $runIds);
        if ($model !== null) {
            $query->where('w.CarModelId', $model);
        }

        return $query;
    }

    private function comparison(Builder $results, ?array $scope = null): Collection
    {
        $query = (clone $results)
            ->join('dbo.VarianceDetails as d', 'd.VarianceResultId', '=', 'r.Id')
            ->leftJoin('dbo.SnapshotOrderDetails as old', 'old.Id', '=', 'd.PreviousOrderDetailId')
            ->join('dbo.SnapshotOrderDetails as latest', 'latest.Id', '=', 'd.LatestOrderDetailId')
            ->whereNotIn('r.Classification', ['BASELINE', 'RETAIN', 'NEEDS_REVIEW'])
            ->whereNotNull('d.VarianceQty')->whereNotNull('latest.OriginalQty')
            ->where(fn (Builder $query) => $query->where('r.Classification', 'NEW_ORDER')->orWhereNotNull('old.OriginalQty'));
        if ($scope !== null) {
            $query->whereBetween('d.SrIssueDate', $scope);
        }

        return $query->selectRaw("d.SrIssueDate, GROUPING(d.SrIssueDate) AS IsTotal, COUNT_BIG(*) AS Compared,
                SUM(CASE WHEN r.Classification = 'NEW_ORDER' THEN CAST(0 AS decimal(18,3)) ELSE old.OriginalQty END) AS PreviousQty,
                SUM(latest.OriginalQty) AS CurrentQty, SUM(d.VarianceQty) AS Delta")
            ->groupByRaw('GROUPING SETS ((d.SrIssueDate), ())')
            ->havingRaw('COUNT_BIG(*) > 0')
            ->orderBy('d.SrIssueDate')->get();
    }
}
