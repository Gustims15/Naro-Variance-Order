<?php

namespace App\Support\Dashboard;

use App\Models\CarMaker;
use App\Models\User;
use App\Support\Exports\ExcelReportNumbers;
use App\Support\Monthly\MonthlyDecimal;
use App\Support\Monthly\MonthlyReportDataProvider;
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

    private function readSummary(
        ?int $carmaker,
        ?int $model,
        string $week,
        array $scope,
        array $knownPeriods,
        bool $latestAcrossDates = false,
        bool $comparisonOnly = false,
        bool $includeComparison = true,
    ): array {
        $empty = [
            'periods' => $knownPeriods, 'week' => $week,
            'snapshot_count' => 0, 'ready_count' => 0,
            'total_products' => null, 'total_qty' => null,
            'net_variance' => null, 'variance_rate' => null,
            'unavailable_qty_products' => 0,
            'distribution' => [], 'period_only_review_count' => 0, 'trend' => [], 'model_ids' => [],
            'excluded_results' => 0, 'comparison_sources' => [], 'version_ids' => [],
        ];
        $start = $scope[0];
        $end = CarbonImmutable::parse($scope[1])->addDay()->toDateString();
        $range = $this->versions($carmaker, $model);
        if (! $latestAcrossDates) {
            $range->where('s.SnapshotDate', '>=', $start)->where('s.SnapshotDate', '<', $end);
        }
        $carmakerIds = (clone $range)->distinct()->orderBy('v.CarMakerId')->pluck('v.CarMakerId')
            ->map(static fn ($id): int => (int) $id)->all();

        if ($carmakerIds === []) {
            return $empty;
        }

        return DB::transaction(function () use ($range, $carmakerIds, $model, $empty, $scope, $comparisonOnly, $includeComparison): array {
            foreach ($carmakerIds as $id) {
                VarianceLock::acquire($id, exclusive: false);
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

            $total = null;
            $modelIds = [];
            if (! $comparisonOnly) {
                $qty = $this->orderTotals($versionIds, $model, $scope);
                $total = $qty->first(static fn ($row): bool => (int) $row->IsTotal === 1);
                $modelIds = $qty->filter(static fn ($row): bool => (int) $row->IsTotal === 0)
                    ->pluck('ModelId')->map(static fn ($id): int => (int) $id)->all();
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
                    'ready' => $run !== null && $run->PreviousDate !== null,
                ];
            })->values()->all();

            $distribution = [];
            $trend = [];
            $net = $rate = null;
            $excluded = 0;
            $periodOnlyReviewCount = 0;

            if ($runIds !== [] && count($runIds) === count($versionIds)) {
                $results = $this->results($runIds, $model);
                if (! $comparisonOnly) {
                    $distribution = (clone $results)->select('r.Classification')
                        ->selectRaw('COUNT_BIG(*) AS Products')->groupBy('r.Classification')->get()
                        ->mapWithKeys(static fn ($row): array => [$row->Classification => (int) $row->Products])->all();

                    $excludedClasses = ['BASELINE', 'RETAIN', 'NEEDS_REVIEW', 'NEW_ORDER'];
                    $excluded = array_sum(array_intersect_key($distribution, array_flip($excludedClasses)));
                    if (! $includeComparison && ($distribution['NEEDS_REVIEW'] ?? 0) > 0) {
                        $periodOnlyReviewCount = $this->periodOnlyReviewCount($results);
                    }
                }
                if ($includeComparison) {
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
            }

            return [
                ...$empty,
                'snapshot_count' => count($versionIds),
                'ready_count' => $runs->filter(static fn ($run): bool => $run->PreviousDate !== null)->count(),
                'total_products' => (int) ($total->Products ?? 0) === 0
                    ? null : (int) ($total->Products ?? 0),
                'total_qty' => isset($total->Qty) ? (string) $total->Qty : null,
                'unavailable_qty_products' => (int) ($total->Unavailable ?? 0),
                'net_variance' => $net, 'variance_rate' => $rate,
                'distribution' => $distribution,
                'period_only_review_count' => $periodOnlyReviewCount,
                'trend' => $trend, 'model_ids' => $modelIds, 'excluded_results' => $excluded,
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

    public function weekly(?int $carmaker, ?int $model, ?string $start, ?string $end, bool $compact = false): array
    {
        $carmakerIds = $this->versions($carmaker, $model)->distinct()->orderBy('v.CarMakerId')
            ->pluck('v.CarMakerId')->map(static fn ($id): int => (int) $id)->all();

        return DB::transaction(function () use ($carmakerIds, $carmaker, $model, $start, $end, $compact): array {
            foreach ($carmakerIds as $id) {
                VarianceLock::acquire($id, exclusive: false);
            }
            $weeks = $this->periods($carmaker, $model);
            if ($start === null && $weeks !== []) {
                $last = $weeks[0];
                $start = max(end($weeks), CarbonImmutable::parse($last)->subWeeks(3)->toDateString());
                $end = CarbonImmutable::parse($last)->addDays(6)->toDateString();
            }
            $selected = $start === null ? [] : array_values(array_filter(array_reverse($weeks),
                static fn (string $week): bool => $week >= $start && $week <= $end));
            $variance = $ids = $weekVersions = [];
            $latest = null;
            if ($start !== null && $weeks !== []) {
                $latest = $this->readSummary($carmaker, $model, $start, [$start, $end], $weeks,
                    latestAcrossDates: true, includeComparison: false);
            }
            if (! $compact && $start !== null) {
                for ($date = CarbonImmutable::parse($start); $date->toDateString() <= $end; $date = $date->addWeek()) {
                    $week = $date->toDateString();
                    $weekEnd = min($end, $date->addDays(6)->toDateString());
                    $row = ! in_array($week, $selected, true) ? null
                        : $this->readSummary($carmaker, $model, $week, [$week, $weekEnd], $weeks,
                            comparisonOnly: true);

                    $previous = null;
                    foreach ($row['trend'] ?? [] as $point) {
                        $previous = MonthlyDecimal::add($previous ?? '0', $point['previous']);
                    }
                    $variance[] = ['date' => $week, 'week' => true, 'variance' => $row['net_variance'] ?? null,
                        'rate' => $row['variance_rate'] ?? null, 'previous_qty' => $previous,
                        'comparison_sources' => $row['comparison_sources'] ?? []];
                    $weekVersions[] = $row['version_ids'] ?? [];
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
            $ids = array_values(array_unique($ids));
            $meta = $ids === [] ? [] : $this->weeklyPeriodMetadata($ids, $model, [$start, $end]);
            foreach ($variance as $i => &$point) {
                $lastDate = CarbonImmutable::parse($point['date'])->addDays(6)->toDateString();
                $point += DashboardImportDates::fromPeriods(array_filter($meta, static fn ($p): bool => in_array((int) $p->VersionId, $weekVersions[$i], true)
                    && substr((string) $p->SrIssueDate, 0, 10) >= $point['date']
                    && substr((string) $p->SrIssueDate, 0, 10) <= $lastDate));
            }
            unset($point);

            [$history, $priorTrend, $sources, $historical, $quantities, $forecast] = $this->latestWeeklyTrend(
                $latest['version_ids'] ?? [],
                $model,
                $start,
                $end
            );

            $allQty = $history !== []
                && ! in_array(null, array_column($history, 'qty'), true);

            $sum = '0';

            if ($allQty) {
                foreach ($history as $point) {
                    $sum = MonthlyDecimal::add($sum, $point['qty']);
                }
            }

            $verifiedLatest = $allQty
                && ! $historical
                && $latest['total_qty'] !== null
                && MonthlyDecimal::compare($sum, $latest['total_qty']) === 0;

            $latest['total_qty'] = $allQty && ($historical || $verifiedLatest)
                ? $sum
                : null;

            $latest['qty_basis'] = $latest['total_qty'] === null
                ? 'unavailable'
                : ($historical ? 'historical' : 'latest');

            $periodComparison = $this->weeklyPeriodComparison(
                $latest['version_ids'] ?? [],
                $model,
                $start,
                $end,
                $verifiedLatest ? $latest['total_qty'] : null,
                $latest['model_ids'] ?? []
            );

            if ($periodComparison['net_variance'] === null) {
                $periodComparison = $this->alignedWeeklyComparison(
                    $history, $sources, $quantities
                );
            } else {
                $periodComparison['comparison_week_count'] = count($history);
            }

            $lastPoint = $history === []
                ? null
                : $history[array_key_last($history)];

            $lastSources = $lastPoint === null
                ? []
                : ($sources[$lastPoint['date']] ?? []);

            $orderFamily = DashboardOrderFamily::fromRows(
                $lastPoint,
                $lastPoint !== null
                    && $lastPoint['qty'] !== null
                    && $lastSources !== []
                    ? $this->weeklyFamilyTotals(
                        $lastSources['version_ids'],
                        $model,
                        [
                            $lastPoint['date'],
                            min(
                                $end,
                                CarbonImmutable::parse($lastPoint['date'])
                                    ->addDays(6)
                                    ->toDateString()
                            ),
                        ],
                        $lastSources['period_ids']
                    )
                    : []
            );

            unset($latest['trend'], $latest['model_ids'], $latest['version_ids']);

            return [...$latest, 'net_variance' => $periodComparison['net_variance'],
                'variance_rate' => $periodComparison['variance_rate'],
                'comparison_week_count' => $periodComparison['comparison_week_count'],
                'selected_week_count' => count($history), 'period_comparison' => $periodComparison,
                'mode' => 'weekly', 'start' => $start, 'end' => $end,
                'order_trend' => $history, ...($compact ? [] : ['order_variance' => $variance]), 'order_family' => $orderFamily,
                'week_over_week' => DashboardWeeklyTrendChange::fromTrend($history, $priorTrend),
                'actual_forecast' => WeeklyForecastActual::rows($forecast, $quantities)];
        }, 3);
    }

    private function latestWeeklyTrend(array $versionIds, ?int $model, ?string $start, ?string $end): array
    {
        if ($start === null || $end === null) {
            return [[], null, [], false, [], []];
        }

        $first = CarbonImmutable::parse($start);
        $prior = $first->subWeek();

        $headers = [];
        $candidates = [];
        $expectedScopes = [];

        if ($versionIds !== []) {
            $worksheets = DB::table('dbo.SnapshotWorksheets as w')
                ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'w.SnapshotVersionId')
                ->whereIntegerInRaw('v.Id', $versionIds);

            if ($model !== null) {
                $worksheets->where('w.CarModelId', $model);
            }

            $scopes = $worksheets->get([
                'v.CarMakerId',
                'w.CarModelId',
            ]);

            foreach ($scopes as $scope) {
                $key = $scope->CarMakerId.':'.$scope->CarModelId;
                $expectedScopes[$key] = (int) $scope->CarModelId;
            }

            $query = $this->versions(null, $model)
                ->join('dbo.CarMakers as c', 'c.Id', '=', 'v.CarMakerId')
                ->join('dbo.SnapshotWorksheets as w', 'w.SnapshotVersionId', '=', 'v.Id')
                ->join('dbo.SnapshotPeriods as p', 'p.SnapshotWorksheetId', '=', 'w.Id')
                ->whereIntegerInRaw(
                    'v.CarMakerId',
                    $scopes->pluck('CarMakerId')->unique()->all()
                )
                ->whereBetween('p.SrIssueDate', [
                    $prior->toDateString(),
                    $end,
                ]);

            if ($model !== null) {
                $query->where('w.CarModelId', $model);
            }

            $candidates = $query
                ->orderByDesc('s.SnapshotDate')
                ->orderByDesc('v.Id')
                ->get([
                    'p.Id as PeriodId',
                    'v.Id as VersionId',
                    'v.CarMakerId',
                    'c.CarMakerName',
                    's.SnapshotDate',
                    'v.ActualUntilDate',
                    'w.CarModelId',
                    'p.SrIssueDate',
                    'p.EtdPort',
                ])->all();

            $selectedVersions = [];

            foreach ($candidates as $period) {
                $scope = $period->CarMakerId.':'.$period->CarModelId;

                if (! isset($expectedScopes[$scope])) {
                    continue;
                }

                $srDate = substr((string) $period->SrIssueDate, 0, 10);
                $key = $scope.':'.$srDate;

                $selectedVersions[$key] ??= (int) $period->VersionId;

                if ($selectedVersions[$key] === (int) $period->VersionId) {
                    $headers[] = $period;
                }
            }
        }

        $forecast = WeeklyForecastActual::select($candidates, $start, $end);
        $required = $headers;
        foreach ($forecast as $fields) {
            foreach ($fields as $group) {
                foreach ($group as $period) {
                    $required[] = $period;
                }
            }
        }
        $history = [];
        $priorTrend = null;
        $sources = [];
        $historical = false;

        for ($date = $prior; $date->toDateString() <= $end; $date = $date->addWeek()) {
            $week = $date->toDateString();
            $weekEnd = min($end, $date->addDays(6)->toDateString());

            $periods = array_values(array_filter(
                $headers,
                static fn ($p): bool =>
                    substr((string) $p->SrIssueDate, 0, 10) >= $week
                    && substr((string) $p->SrIssueDate, 0, 10) <= $weekEnd
            ));

            $actualScopes = [];
            $selectedIds = [];
            $periodIds = [];

            foreach ($periods as $period) {
                $actualScopes[$period->CarMakerId.':'.$period->CarModelId] = true;
                $selectedIds[] = (int) $period->VersionId;
                $periodIds[] = (int) $period->PeriodId;

                if ($week >= $start && ! in_array((int) $period->VersionId, $versionIds, true)) {
                    $historical = true;
                }
            }

            $selectedIds = array_values(array_unique($selectedIds));
            $periodIds = array_values(array_unique($periodIds));

            $covered = $expectedScopes !== []
                && array_diff_key($expectedScopes, $actualScopes) === []
                && DashboardPeriodComparison::sameWeeklyPeriods($periods, $periods);
            $baseline = $covered && $week >= $start
                ? DashboardPeriodComparison::weeklyBaselinePeriods($periods, $candidates, $versionIds)
                : [];
            foreach ($baseline as $period) {
                $required[] = $period;
            }
            $sources[$week] = [
                'version_ids' => $selectedIds,
                'period_ids' => $periodIds,
                'periods' => $periods,
                'baseline' => $baseline,
                'covered' => $covered,
            ];
        }

        $quantities = $this->weeklyPeriodQuantities($required, $model);
        foreach ($sources as $week => $source) {
            $periods = $source['periods'];
            $qty = $source['covered'] ? DashboardPeriodComparison::periodTotal($periods, $quantities) : null;
            $point = [
                'date' => $week,
                'week' => true,
                'qty' => $qty,
                ...DashboardImportDates::fromPeriods($periods),
            ];

            if ($week < $start) {
                $priorTrend = $point;
            } else {
                $history[] = $point;
            }
        }

        return [$history, $priorTrend, $sources, $historical, $quantities, $forecast];
    }

    private function alignedWeeklyComparison(array $history, array $sources, array $quantities): array
    {
        $weeks = [];
        foreach ($history as $point) {
            if ($point['qty'] === null) {
                continue;
            }
            $source = $sources[$point['date']];
            $previous = DashboardPeriodComparison::periodTotal($source['baseline'], $quantities);
            if ($previous === null) {
                continue;
            }
            $weeks[] = [
                'previous_qty' => $previous,
                'current_qty' => $point['qty'],
                'sources' => DashboardPeriodComparison::weeklySources($source['periods'], $source['baseline']),
            ];
        }

        return DashboardPeriodComparison::alignedWeeklyTotals($weeks, count($history));
    }

    private static function weeklyVarianceTotals(array $weeks): array
    {
        $net = $previous = '0';
        $compared = 0;
        foreach ($weeks as $week) {
            if ($week['variance'] === null || $week['previous_qty'] === null) {
                continue;
            }
            $net = MonthlyDecimal::add($net, $week['variance']);
            $previous = MonthlyDecimal::add($previous, $week['previous_qty']);
            $compared++;
        }

        return [
            'net_variance' => $compared === 0 ? null : $net,
            'variance_rate' => $compared === 0 || ExcelReportNumbers::zero($previous) ? null : ExcelReportNumbers::ratio($net, $previous),
            'comparison_week_count' => $compared,
            'selected_week_count' => count($weeks),
        ];
    }

    public function monthly(User $actor, ?int $carmaker, ?int $model, string $month): array
    {
        $carmakers = $this->versions($carmaker, $model)->distinct()->pluck('v.CarMakerId')
            ->map(static fn ($id): int => (int) $id)->all();

        $empty = ['mode' => 'monthly', 'month' => $month, 'snapshot_count' => 0, 'ready_count' => 0,
            'total_products' => null, 'total_qty' => null, 'net_variance' => null, 'variance_rate' => null,
            'distribution' => [], 'order_trend' => [], 'order_variance' => [], 'week_over_week' => [], 'actual_forecast' => [],
            'qty_basis' => 'unavailable', 'comparable_qty' => null, 'comparable_qty_products' => 0,
            'comparison_sources' => [], 'excluded_results' => 0, 'unavailable_qty_products' => 0,
            'period_comparison' => DashboardPeriodComparison::totals(null, null),
            'order_family' => DashboardOrderFamily::fromRows(null, [])];
        if ($carmakers === [] || ! in_array($month, $this->months($carmaker, $model), true)) {
            return $empty;
        }

        return DB::transaction(function () use ($actor, $carmakers, $model, $month, $empty): array {
            sort($carmakers);
            foreach ($carmakers as $id) {
                VarianceLock::acquire($id, exclusive: false);
            }
            $report = app(MonthlyReportDataProvider::class)->aggregateDashboard($actor, $carmakers, $model, $month);
            $summaries = $report['monthly_summary'];
            $endpoints = $comparable = $distribution = $comparisonSources = [];
            $dates = $report['dashboard_period_dates'] ?? [];
            $verifiedLatestQty = self::verifiedMonthlyQty($summaries);
            $products = $ready = 0;
            $comparableQty = '0';
            foreach ($summaries as $row) {
                $scope = $row['customer_id'].':'.$row['model_type_id'];
                $products += $row['total_products'];
                $ready += (int) $row['comparison_available'];
                $endpoints[$scope] = $row['latest_snapshot_version_id'];
                $sources = array_column($row['source_snapshots'], 'snapshot_date', 'snapshot_version_id');
                $comparisonSources[] = [
                    'carmaker' => $row['customer_name'],
                    'carlane' => $row['model_type'],
                    'current' => $sources[$row['latest_snapshot_version_id'] ?? 0] ?? null,
                    'previous' => $sources[$row['baseline_snapshot_version_id'] ?? 0] ?? null,
                    'ready' => $row['comparison_available'],
                ];
            }
            foreach ($report['monthly_variance_analysis'] as $row) {
                $status = $row['comparison_status'];
                $key = json_encode([$row['customer_id'], $row['model_type_id'], $row['product_no']], JSON_THROW_ON_ERROR);
                if ($status === 'COMPARABLE') {
                    $comparable[$key] = true;
                    $comparableQty = MonthlyDecimal::add($comparableQty, $row['latest_qty']);
                    $sign = MonthlyDecimal::compare($row['variance_qty'], '0');
                    $status = $sign > 0 ? 'INCREASED' : ($sign < 0 ? 'DECREASED' : 'UNCHANGED');
                }
                $distribution[$status] = ($distribution[$status] ?? 0) + 1;
            }
            $trend = $missing = $familyByWeek = [];
            foreach ($report['monthly_breakdown'] as $row) {
                $scope = $row['customer_id'].':'.$row['model_type_id'];
                if ($row['week'] === null || ($endpoints[$scope] ?? null) !== $row['snapshot_version_id']) {
                    continue;
                }
                $w = $row['week'];
                $familyByWeek[$w][] = ['family' => $row['family'], 'qty' => $row['qty']];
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
            }
            unset($report);
            ksort($dates);
            $history = [];
            $total = '0';
            $endpointsComplete = $endpoints !== [] && ! in_array(null, $endpoints, true);
            $totalKnown = $dates !== [] && $endpointsComplete && $verifiedLatestQty !== null;
            foreach ($dates as $w => $srDates) {
                $date = min(array_keys($srDates));
                $qty = isset($missing[$w]) ? null : ($trend[$w] ?? null);
                
                if (! $endpointsComplete || $verifiedLatestQty === null) {
                    $qty = null;
                }
                $history[] = ['date' => $date, 'label' => 'W'.$w, 'time_chart_week' => $w, 'qty' => $qty];
                if ($qty === null) {
                    $totalKnown = false;
                } else {
                    $total = MonthlyDecimal::add($total, $qty);
                }
            }

            $totalKnown = $totalKnown && MonthlyDecimal::compare($total, $verifiedLatestQty ?? '0') === 0;

            $comparableTrendTotal = '0';
            foreach ($comparableTrend as $qty) {
                $comparableTrendTotal = MonthlyDecimal::add($comparableTrendTotal, $qty);
            }
            $useComparable = ! $totalKnown && $comparable !== [] && $comparableTrend !== []
                && MonthlyDecimal::compare($comparableTrendTotal, $comparableQty) === 0;
            if (! $totalKnown) {
                foreach ($history as &$point) {
                    $point['qty'] = $useComparable ? ($comparableTrend[$point['time_chart_week']] ?? null) : null;
                }
                unset($point);
            }

            [$selected, $paired, $metadata] = $this->monthlyMatchedPeriods(array_keys($snapshotIds), $model, $month, $endpoints);
            $trendHeaders = [];
            foreach ($metadata as $period) {
                $scope = $period->CarMakerId.':'.$period->CarModelId;
                if (($endpoints[$scope] ?? null) === (int) $period->VersionId) {
                    $trendHeaders[(int) $period->TimeChartWeek][] = $period;
                }
            }
            foreach ($history as &$point) {
                $labels = DashboardImportDates::fromPeriods($trendHeaders[$point['time_chart_week']] ?? []);
                if ($labels['sr_dates'] === []) {
                    $labels['sr_dates'] = array_keys($dates[$point['time_chart_week']] ?? []);
                    sort($labels['sr_dates'], SORT_STRING);
                }
                $point += $labels;
            }
            unset($point);

            $priorTrend = $totalKnown && $history !== []
                ? $this->monthlyPriorTrend($history[0], $endpoints, $trendHeaders[$history[0]['time_chart_week']] ?? [])
                : null;
            $lastPoint = $history === [] ? null : $history[array_key_last($history)];
            $orderFamily = DashboardOrderFamily::fromRows($lastPoint,
                $totalKnown && $lastPoint !== null ? ($familyByWeek[$lastPoint['time_chart_week']] ?? []) : []);
            $variance = self::monthlyVariancePoints($dates, $selected, $paired);
            $actualPairs = $paired->filter(static fn ($row): bool => $selected[(int) $row->PeriodId]['actual'] === true);
            $actualForecast = $this->monthlyForecastActual(array_keys($snapshotIds), $model, $month, $actualPairs);

            return [...$empty, ...self::weeklyVarianceTotals($variance), 'snapshot_count' => count($summaries), 'ready_count' => $ready,
                'total_products' => $summaries === [] ? null : $products,
                'total_qty' => $totalKnown ? $total : null,
                'period_comparison' => DashboardPeriodComparison::totals(
                    self::verifiedMonthlyQty($summaries, 'baseline_snapshot_version_id'),
                    $totalKnown ? $total : null,
                    $comparisonSources,
                ),
                'qty_basis' => $totalKnown ? 'complete' : ($useComparable ? 'comparable' : 'unavailable'),
                'comparable_qty' => $useComparable ? $comparableQty : null,
                'comparable_qty_products' => count($comparable),
                'distribution' => $distribution, 'order_trend' => $history, 'order_variance' => $variance, 'order_family' => $orderFamily,
                'week_over_week' => DashboardWeeklyTrendChange::fromTrend($history, $priorTrend),
                'previous_week_outside_filter' => $priorTrend,
                'excluded_results' => array_sum($distribution) - count($comparable),
                'comparison_sources' => $comparisonSources,
                'actual_forecast' => $actualForecast];
        }, 3);
    }

    private function monthlyPriorTrend(array $first, array $endpoints, array $firstHeaders): ?array
    {
        if ((int) $first['time_chart_week'] !== 1 || $first['qty'] === null || $endpoints === []) {
            return null;
        }

        $firstWeek = CarbonImmutable::parse($first['date'])->startOfWeek(CarbonImmutable::MONDAY);
        $priorWeek = $firstWeek->subWeek();
        $scopeDates = [$priorWeek->toDateString(), $priorWeek->addDays(6)->toDateString()];
        $headersByScope = [];
        foreach ($firstHeaders as $header) {
            $headersByScope[$header->CarMakerId.':'.$header->CarModelId][] = $header;
        }

        $qty = '0';
        $allHeaders = [];
        foreach ($endpoints as $scope => $versionId) {
            [$maker, $lane] = array_map('intval', explode(':', $scope));
            $current = $headersByScope[$scope] ?? [];
            if ($versionId === null || count($current) !== 1
                || (int) $current[0]->VersionId !== (int) $versionId
                || CarbonImmutable::parse($current[0]->SrIssueDate)->startOfWeek(CarbonImmutable::MONDAY)->toDateString() !== $firstWeek->toDateString()) {
                return null;
            }

            $headers = $this->weeklyPeriodMetadata([(int) $versionId], $lane, $scopeDates);
            if (count($headers) !== 1 || (int) $headers[0]->CarMakerId !== $maker
                || ! DashboardPeriodComparison::sameWeeklyPeriods($headers, $headers)) {
                return null;
            }
            $total = $this->orderTotals([(int) $versionId], $lane, $scopeDates)
                ->first(static fn ($row): bool => (int) $row->IsTotal === 1);
            if (! isset($total->Qty)) {
                return null;
            }
            $qty = MonthlyDecimal::add($qty, (string) $total->Qty);
            $allHeaders = array_merge($allHeaders, $headers);
        }

        $labels = DashboardImportDates::fromPeriods($allHeaders);

        return ['date' => min($labels['sr_dates']), 'week' => true, 'qty' => $qty, ...$labels];
    }

    private static function verifiedMonthlyQty(array $summaries, string $endpoint = 'latest_snapshot_version_id'): ?string
    {
        if ($summaries === []) {
            return null;
        }
        $sum = '0';
        foreach ($summaries as $row) {
            if ($endpoint === 'baseline_snapshot_version_id' && ! $row['comparison_available']) {
                return null;
            }
            $latest = $row[$endpoint];
            $found = false;
            foreach ($row['snapshot_totals'] ?? [] as $snapshot) {
                if ($latest !== null && $snapshot['snapshot_version_id'] === $latest
                    && $snapshot['coverage_status'] === 'VERIFIED_COMPLETE' && $snapshot['qty'] !== null) {
                    $sum = MonthlyDecimal::add($sum, $snapshot['qty']);
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                return null;
            }
        }

        return $sum;
    }

    private function weeklyPeriodComparison(array $versionIds, ?int $model, ?string $start, ?string $end, ?string $currentQty, array $currentModelIds): array
    {
        if ($versionIds === [] || $start === null || $end === null || $currentQty === null) {
            return DashboardPeriodComparison::totals(null, $currentQty);
        }

        $current = $this->versions(null, null)->whereIntegerInRaw('v.Id', $versionIds)
            ->join('dbo.CarMakers as c', 'c.Id', '=', 'v.CarMakerId')
            ->get(['v.Id', 'v.CarMakerId', 's.SnapshotDate', 'c.CarMakerName']);
        $previousIds = $sources = [];
        foreach ($current as $row) {
            
            $previous = $this->versions((int) $row->CarMakerId, null)
                ->where('s.SnapshotDate', '<', $row->SnapshotDate)
                ->orderByDesc('s.SnapshotDate')->orderByDesc('v.Id')
                ->first(['v.Id', 's.SnapshotDate']);
            $sources[] = [
                'carmaker' => $row->CarMakerName,
                'current' => substr((string) $row->SnapshotDate, 0, 10),
                'previous' => $previous === null ? null : substr((string) $previous->SnapshotDate, 0, 10),
            ];
            if ($previous !== null) {
                $previousIds[] = (int) $previous->Id;
            }
        }
        if ($current->count() !== count($versionIds) || count($previousIds) !== count($versionIds)) {
            return DashboardPeriodComparison::totals(null, $currentQty, $sources);
        }

        $scope = [$start, $end];
        $after = $this->weeklyPeriodMetadata($versionIds, $model, $scope);
        $before = $this->weeklyPeriodMetadata($previousIds, $model, $scope);
        if (! DashboardPeriodComparison::sameWeeklyPeriods($after, $before)
            || array_diff($current->pluck('CarMakerId')->map(static fn ($id): int => (int) $id)->all(),
                array_map(static fn ($row): int => (int) $row->CarMakerId, $after)) !== []) {
            return DashboardPeriodComparison::totals(null, $currentQty, $sources);
        }

        $old = $this->orderTotals($previousIds, $model, $scope);
        $oldTotal = $old->first(static fn ($row): bool => (int) $row->IsTotal === 1);
        $previousQty = isset($oldTotal->Qty) ? (string) $oldTotal->Qty : null;

        $expectedModels = array_unique(array_map(static fn ($row): int => (int) $row->CarModelId, $before));
        $actualModels = $old->filter(static fn ($row): bool => (int) $row->IsTotal === 0)
            ->pluck('ModelId')->map(static fn ($id): int => (int) $id)->all();
        if (array_diff($expectedModels, $actualModels) !== []
            || array_diff($expectedModels, $currentModelIds) !== []) {
            $previousQty = null;
        }

        return DashboardPeriodComparison::totals($previousQty, $currentQty, $sources);
    }

    private function weeklyPeriodMetadata(array $versions, ?int $model, array $scope): array
    {
        $query = DB::table('dbo.SnapshotPeriods as p')
            ->join('dbo.SnapshotWorksheets as w', 'w.Id', '=', 'p.SnapshotWorksheetId')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'w.SnapshotVersionId')
            ->whereIntegerInRaw('v.Id', $versions)
            ->whereBetween('p.SrIssueDate', $scope);
        if ($model !== null) {
            $query->where('w.CarModelId', $model);
        }

        return $query->get(['v.Id as VersionId', 'v.CarMakerId', 'w.CarModelId', 'p.SrIssueDate', 'p.EtdPort'])->all();
    }

    private function matchedOrderQuery(array $versionIds): Builder
    {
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
            ->whereNotNull('d.VarianceQty')->whereNotNull('actual.OriginalQty')->whereNotNull('forecast.OriginalQty')
            ->whereColumn('ap.SrIssueDate', 'fp.SrIssueDate')
            ->whereColumn('fp.SrIssueDate', '>', 'prior.ActualUntilDate');
        self::constrainComparablePeriodResults($query);

        return $query;
    }

    private static function selectMonthlyPeriods(iterable $metadata, array $endpoints): array
    {
        $candidates = [];
        foreach ($metadata as $row) {
            $scope = $row->CarMakerId.':'.$row->CarModelId;
            $date = substr((string) $row->SrIssueDate, 0, 10);
            $version = (int) $row->VersionId;
            $actual = $row->ActualUntilDate === null ? null : $date <= substr((string) $row->ActualUntilDate, 0, 10);
        
            $candidates[$scope][$date][$version] ??= [
                'actual' => $actual, 'week' => (int) $row->TimeChartWeek,
                'date' => $date, 'scope' => $scope, 'version' => $version,
                'snapshot' => substr((string) $row->SnapshotDate, 0, 10), 'ids' => [],
                'headers' => DashboardImportDates::fromPeriods([(object) ['SrIssueDate' => $row->SrIssueDate, 'EtdPort' => $row->EtdPort ?? null]]),
            ];
            $candidates[$scope][$date][$version]['ids'][] = (int) $row->PeriodId;
        }
        $selected = [];
        foreach ($candidates as $scope => $scopeDates) {
            foreach ($scopeDates as $versions) {
                $pick = null;
                foreach ($versions as $candidate) {
                    if ($candidate['actual'] === true) {
                        $pick = $candidate;
                        break;
                    }
                }
                $pick ??= $versions[$endpoints[$scope] ?? 0] ?? null;
                
                if ($pick !== null && $pick['actual'] !== null && $pick['week'] > 0 && count($pick['ids']) === 1) {
                    $selected[$pick['ids'][0]] = $pick;
                }
            }
        }

        return $selected;
    }

    private function monthlyMatchedPeriods(array $versionIds, ?int $model, string $month, array $endpoints): array
    {
        if ($versionIds === []) {
            return [[], collect(), []];
        }
        [$year, $number] = array_map(intval(...), explode('-', $month));
        $metadata = DB::table('dbo.SnapshotPeriods as p')
            ->join('dbo.SnapshotWorksheets as w', 'w.Id', '=', 'p.SnapshotWorksheetId')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'w.SnapshotVersionId')
            ->join('dbo.Snapshots as s', 's.Id', '=', 'v.SnapshotId')
            ->whereIntegerInRaw('v.Id', $versionIds)
            ->where('p.TimeChartYear', $year)->where('p.TimeChartMonth', $number)
            ->whereNotNull('p.SrIssueDate');
        if ($model !== null) {
            $metadata->where('w.CarModelId', $model);
        }
        $metadata = $metadata->orderBy('s.SnapshotDate')->orderBy('v.Id')->get([
            'p.Id as PeriodId', 'p.SrIssueDate', 'p.EtdPort', 'p.TimeChartWeek', 's.SnapshotDate',
            'w.CarModelId', 'v.Id as VersionId', 'v.CarMakerId', 'v.ActualUntilDate',
        ]);
        $selected = self::selectMonthlyPeriods($metadata, $endpoints);
        if ($selected === []) {
            return [[], collect(), $metadata];
        }

        $rows = $this->matchedOrderQuery(array_values(array_unique(array_column($selected, 'version'))))
            ->join('dbo.Snapshots as ps', 'ps.Id', '=', 'prior.SnapshotId')
            ->whereColumn('ps.SnapshotDate', '<', 's.SnapshotDate')
            ->whereIntegerInRaw('ap.Id', array_keys($selected))
            ->where('fp.TimeChartYear', $year)->where('fp.TimeChartMonth', $number)
            ->whereColumn('ap.TimeChartWeek', 'fp.TimeChartWeek')
            ->where(fn (Builder $period) => $period->whereColumn('ap.EtdPort', 'fp.EtdPort')
                ->orWhere(fn (Builder $empty) => $empty->whereNull('ap.EtdPort')->whereNull('fp.EtdPort')))
            ->select('ap.Id as PeriodId', 'v.CarMakerId', 'w.CarModelId', 'v.Id', 's.SnapshotDate',
                'ps.SnapshotDate as PreviousDate', 'ap.SrIssueDate')
            ->selectRaw('MIN(prior.Id) AS PreviousVersionId')
            ->selectRaw('SUM(actual.OriginalQty) AS ActualQty, SUM(forecast.OriginalQty) AS ForecastQty, COUNT_BIG(*) AS Compared')
            ->groupBy('ap.Id', 'v.CarMakerId', 'w.CarModelId', 'v.Id', 's.SnapshotDate', 'ps.SnapshotDate', 'ap.SrIssueDate')
            ->get();

        return [$selected, $rows, $metadata];
    }

    private static function monthlyVariancePoints(array $dates, array $selected, iterable $rows): array
    {
        $totals = [];
        foreach ($rows as $row) {
            $period = $selected[(int) $row->PeriodId] ?? null;
            if ($period === null || (int) $row->Compared < 1 || $row->ActualQty === null || $row->ForecastQty === null) {
                continue;
            }
            $w = $period['week'];
            $totals[$w]['current'] = MonthlyDecimal::add($totals[$w]['current'] ?? '0', (string) $row->ActualQty);
            $totals[$w]['previous'] = MonthlyDecimal::add($totals[$w]['previous'] ?? '0', (string) $row->ForecastQty);
            $totals[$w]['sources'][] = [
                'scope' => $period['scope'], 'sr' => $period['date'], 'basis' => $period['actual'] ? 'actual' : 'forecast',
                'current' => $period['snapshot'], 'previous' => substr((string) $row->PreviousDate, 0, 10),
                'compared' => (int) $row->Compared,
                'current_qty' => (string) $row->ActualQty, 'previous_qty' => (string) $row->ForecastQty,
            ];
        }
        $headers = [];
        foreach ($selected as $period) {
            $w = $period['week'];
            $headers[$w] = DashboardImportDates::merge($headers[$w] ?? [], $period['headers'] ?? []);
        }
        $points = [];
        foreach ($dates as $w => $srDates) {
            $old = $totals[$w]['previous'] ?? null;
            $current = $totals[$w]['current'] ?? null;
            $delta = $old === null || $current === null ? null : MonthlyDecimal::subtract($current, $old);
            $labels = $headers[$w] ?? DashboardImportDates::fromPeriods([]);
            if ($labels['sr_dates'] === []) {
                $labels['sr_dates'] = array_keys($srDates);
                sort($labels['sr_dates'], SORT_STRING);
            }
            $points[] = ['date' => min(array_keys($srDates)), 'label' => 'W'.$w, 'variance' => $delta,
                'rate' => $delta === null || ExcelReportNumbers::zero($old) ? null : ExcelReportNumbers::ratio($delta, $old),
                'previous_qty' => $old, 'current_qty' => $current, 'comparison_sources' => $totals[$w]['sources'] ?? [],
                ...$labels];
        }

        return $points;
    }

    private function weeklyPeriodQuantities(array $required, ?int $model): array
    {
        $versions = $periodIds = [];
        foreach ($required as $period) {
            $versions[(int) $period->VersionId] = true;
            $periodIds[(int) $period->PeriodId] = true;
        }
        if ($periodIds === []) {
            return [];
        }

        $perProduct = DB::query()->fromSub($this->canonicalProducts(array_keys($versions), $model), 'c')
            ->join('dbo.SnapshotProducts as sp', 'sp.Id', '=', 'c.ProductId')
            ->join('dbo.SnapshotPeriods as p', 'p.SnapshotWorksheetId', '=', 'sp.SnapshotWorksheetId')
            ->leftJoin('dbo.SnapshotOrderDetails as d', static function ($join): void {
                $join->on('d.SnapshotPeriodId', '=', 'p.Id')
                    ->on('d.SnapshotProductId', '=', 'c.ProductId')
                    ->on('d.SnapshotWorksheetId', '=', 'sp.SnapshotWorksheetId');
            })
            ->whereIntegerInRaw('p.Id', array_keys($periodIds))
            ->selectRaw('p.Id AS PeriodId, CASE WHEN c.Copies = 1 AND COUNT_BIG(d.Id) = 1
                THEN MIN(d.OriginalQty) END AS Qty')
            ->groupBy('p.Id', 'c.ProductId', 'c.Copies');

        return DB::query()->fromSub($perProduct, 'q')
            ->selectRaw('q.PeriodId, CASE WHEN COUNT_BIG(*) = COUNT_BIG(q.Qty) THEN SUM(q.Qty) END AS Qty')
            ->groupBy('q.PeriodId')->get()->pluck('Qty', 'PeriodId')->all();
    }

    private function monthlyForecastActual(array $versionIds, ?int $model, string $month, Collection $rows): array
    {
        if ($versionIds === []) {
            return [];
        }
        [$year, $number] = array_map(intval(...), explode('-', $month));
        $headerIds = array_values(array_unique(array_merge($versionIds,
            $rows->pluck('PreviousVersionId')->filter()->map(static fn ($id): int => (int) $id)->all())));
        $dates = DB::table('dbo.SnapshotPeriods as p')
            ->join('dbo.SnapshotWorksheets as w', 'w.Id', '=', 'p.SnapshotWorksheetId')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'w.SnapshotVersionId')
            ->whereIntegerInRaw('w.SnapshotVersionId', $headerIds)->whereNotNull('p.SrIssueDate');
        if ($model !== null) {
            $dates->where('w.CarModelId', $model);
        }
        $dates->where('p.TimeChartYear', $year)->where('p.TimeChartMonth', $number);
        $seen = $result = [];
        $emptyPoint = ['actual' => null, 'forecast' => null];
        $headers = [];
        $seedIds = array_fill_keys($versionIds, true);
        foreach ($dates->get(['w.SnapshotVersionId', 'v.CarMakerId', 'w.CarModelId', 'p.SrIssueDate', 'p.EtdPort']) as $period) {
            $date = substr((string) $period->SrIssueDate, 0, 10);
            $key = $period->SnapshotVersionId.':'.$period->CarMakerId.':'.$period->CarModelId.':'.$date;
            $headers[$key][] = $period;
            if (isset($seedIds[(int) $period->SnapshotVersionId])) {
                $result[$date] ??= ['date' => $date, ...$emptyPoint, 'sr_dates' => [$date], 'etd_dates' => [], 'etd_missing' => false];
            }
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
            $currentKey = $row->Id.':'.$key;
            $previousKey = $row->PreviousVersionId.':'.$key;
            $result[$date] = array_replace($result[$date], DashboardImportDates::merge($result[$date],
                DashboardImportDates::fromPeriods([...($headers[$currentKey] ?? []), ...($headers[$previousKey] ?? [])])));
        }
        $unpairedDates = array_keys(array_filter($result, static fn (array $row): bool => $row['actual'] === null && $row['forecast'] === null));
        if ($unpairedDates !== []) {
            foreach ($this->unpairedOrderObservations($versionIds, $model, $unpairedDates, $month) as $date => $observation) {
                $result[$date] = array_replace($result[$date], $observation);
            }
        }
        ksort($result);

        return array_values($result);
    }

    private function unpairedOrderObservations(array $versionIds, ?int $model, array $dates, string $month): array
    {
        $canonical = DB::query()->fromSub($this->canonicalProducts($versionIds, $model), 'c')
            ->join('dbo.SnapshotProducts as sp', 'sp.Id', '=', 'c.ProductId')
            ->get(['c.ProductId', 'c.Copies', 'sp.SnapshotWorksheetId']);
        $products = [];
        foreach ($canonical as $product) {
            $products[(int) $product->SnapshotWorksheetId][(int) $product->ProductId] = (int) $product->Copies;
        }
        unset($canonical);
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
        [$year, $number] = array_map(intval(...), explode('-', $month));
        $periods->where('p.TimeChartYear', $year)->where('p.TimeChartMonth', $number);
        $candidates = $periodHeaders = [];
        foreach ($periods->orderBy('s.SnapshotDate')->orderBy('v.Id')->get([
            'p.Id', 'p.SnapshotWorksheetId', 'p.SrIssueDate', 'p.EtdPort', 'w.CarModelId',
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
            $periodHeaders[(int) $period->Id] = $period;
        }

        $observations = $selectedPeriods = $expected = $valid = [];
        foreach ($candidates as $versions) {
            $selected = [];
          
            foreach ($versions as $candidate) {
                $selected[$candidate['field']] = $candidate;
                if ($candidate['field'] === 'actual') {
                    break;
                }
            }
            foreach ($selected as $field => $candidate) {
                $date = $candidate['date'];
                $observations[$date] ??= ['actual' => null, 'forecast' => null];
                foreach ($candidate['periods'] as $worksheetId => $periodIds) {
                    $expected[$date][$field] = ($expected[$date][$field] ?? 0) + count($products[$worksheetId]);
                 
                    if (count($periodIds) === 1) {
                        $selectedPeriods[$periodIds[0]] = [
                            'date' => $date, 'field' => $field, 'worksheet' => $worksheetId,
                        ];
                    }
                }
            }
        }

        if ($selectedPeriods !== []) {
            $details = DB::table('dbo.SnapshotOrderDetails')
                ->whereIntegerInRaw('SnapshotPeriodId', array_keys($selectedPeriods))
                ->select('SnapshotPeriodId', 'SnapshotProductId', 'SnapshotWorksheetId')
                ->selectRaw('COUNT_BIG(*) AS Copies, MIN(OriginalQty) AS Qty')
                ->groupBy('SnapshotPeriodId', 'SnapshotProductId', 'SnapshotWorksheetId');
            $contributing = [];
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
                $date = $selected['date'];
                $valid[$date][$field] = ($valid[$date][$field] ?? 0) + 1;
                $contributing[$selected['date']][(int) $detail->SnapshotPeriodId] = true;
                unset($point);
            }
            foreach ($contributing as $date => $periodIds) {
                $observations[$date] += DashboardImportDates::fromPeriods(array_intersect_key($periodHeaders, $periodIds));
            }
        }

        foreach ($observations as $date => &$point) {
            $point['independent_observation'] = $point['actual'] !== null || $point['forecast'] !== null;
            $point['partial_observation'] = false;
            foreach (['actual', 'forecast'] as $field) {
                if ($point[$field] !== null && ($valid[$date][$field] ?? 0) < ($expected[$date][$field] ?? 0)) {
                    $point['partial_observation'] = true;
                }
            }
        }
        unset($point);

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

    private function orderProductTotals(array $versionIds, ?int $model, array $scope, ?array $periodIds = null): Builder
    {
        $perProduct = DB::query()->fromSub($this->canonicalProducts($versionIds, $model), 'p');
        $periods = DB::table('dbo.SnapshotPeriods as sp')
            ->join('dbo.SnapshotWorksheets as sw', 'sw.Id', '=', 'sp.SnapshotWorksheetId')
            ->whereIntegerInRaw('sw.SnapshotVersionId', $versionIds)
            ->whereBetween('sp.SrIssueDate', $scope);
        if ($model !== null) {
            $periods->where('sw.CarModelId', $model);
        }
        if ($periodIds !== null) {
            $periods->whereIntegerInRaw('sp.Id', $periodIds);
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
        $perProduct->select('p.CarMakerId', 'p.CarModelId', 'p.ProductId')
            ->selectRaw('CASE WHEN p.Copies = 1 AND '.$coverage.'
                AND COUNT_BIG(d.Id) = COUNT_BIG(d.OriginalQty)
                THEN SUM(d.OriginalQty) END AS Qty')
            ->groupBy('p.CarMakerId', 'p.CarModelId', 'p.ProductId', 'p.Copies');

        return $perProduct;
    }

    private function weeklyFamilyTotals(array $versionIds, ?int $model, array $scope, ?array $periodIds = null): array
    {
        return DB::query()->fromSub($this->orderProductTotals($versionIds, $model, $scope, $periodIds), 'p')
            ->join('dbo.SnapshotProducts as source', 'source.Id', '=', 'p.ProductId')
            ->groupBy('source.Family')
            ->selectRaw('source.Family AS family,
                CASE WHEN COUNT_BIG(*) = COUNT_BIG(p.Qty) THEN SUM(p.Qty) END AS qty')
            ->get()->map(static fn ($row): array => ['family' => $row->family, 'qty' => $row->qty])->all();
    }

    private function orderTotals(array $versionIds, ?int $model, array $scope, ?array $periodIds = null): Collection
    {
        return DB::query()->fromSub($this->orderProductTotals($versionIds, $model, $scope, $periodIds), 'p')
            ->join('dbo.CarModels as m', 'm.Id', '=', 'p.CarModelId')
            ->join('dbo.CarMakers as c', 'c.Id', '=', 'p.CarMakerId')
            ->selectRaw('c.CarMakerName, m.Id AS ModelId, m.CarModelName AS ModelName, GROUPING(m.Id) AS IsTotal,
                COUNT_BIG(*) AS Products, COUNT_BIG(*) - COUNT_BIG(p.Qty) AS Unavailable,
                CASE WHEN COUNT_BIG(*) = COUNT_BIG(p.Qty) THEN SUM(p.Qty) END AS Qty')
            ->groupByRaw('GROUPING SETS ((c.Id, c.CarMakerName, m.Id, m.CarModelName), ())')
            ->orderBy('c.CarMakerName')->orderBy('m.CarModelName')->get();
    }

    private function periodOnlyReviewCount(Builder $results): int
    {
        $query = (clone $results)
            ->where('r.Classification', 'NEEDS_REVIEW')
            ->where('r.ReviewReason', 'PERIOD_OR_QTY_MISSING')
            ->whereNotNull('r.PreviousProductId')
            ->whereNotNull('r.LatestProductId')
            ->join('dbo.VarianceDetails as d', 'd.VarianceResultId', '=', 'r.Id')
            ->leftJoin('dbo.SnapshotOrderDetails as old', 'old.Id', '=', 'd.PreviousOrderDetailId')
            ->leftJoin('dbo.SnapshotOrderDetails as latest', 'latest.Id', '=', 'd.LatestOrderDetailId')
            ->select('r.Id')
            ->groupBy('r.Id')
            ->havingRaw("
                MAX(CASE
                    WHEN d.ComparisonStatus = 'PERIOD_MISSING'
                        AND d.PreviousOrderDetailId IS NULL
                        AND latest.Id IS NOT NULL
                    THEN 1 ELSE 0
                END) = 1
            ")
            ->havingRaw("
                MAX(CASE
                    WHEN d.ComparisonStatus IS NULL
                        OR d.ComparisonStatus NOT IN (
                            'PERIOD_MISSING',
                            'INCREASED',
                            'DECREASED',
                            'UNCHANGED'
                        )
                        OR (
                            d.PreviousOrderDetailId IS NOT NULL
                            AND (
                                old.Id IS NULL
                                OR old.OriginalQty IS NULL
                                OR old.OriginalCum IS NULL
                            )
                        )
                        OR (
                            d.LatestOrderDetailId IS NOT NULL
                            AND (
                                latest.Id IS NULL
                                OR latest.OriginalQty IS NULL
                                OR latest.OriginalCum IS NULL
                            )
                        )
                        OR (old.Id IS NULL AND latest.Id IS NULL)
                    THEN 1 ELSE 0
                END) = 0
            ");

        return DB::query()->fromSub($query, 'period_only')->count();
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

    private static function constrainComparablePeriodResults(Builder $query): void
    {
        $query->where(function (Builder $result): void {
            $result->whereIn('r.Classification', ['INCREASED', 'DECREASED', 'UNCHANGED', 'MIXED'])
                ->orWhere(function (Builder $review): void {
                    $review->where('r.Classification', 'NEEDS_REVIEW')
                        ->where('r.ReviewReason', 'PERIOD_OR_QTY_MISSING');
                });
        })->whereIn('d.ComparisonStatus', ['INCREASED', 'DECREASED', 'UNCHANGED']);
    }

    private function comparison(Builder $results, array $scope): Collection
    {
        $query = (clone $results)
            ->join('dbo.VarianceDetails as d', 'd.VarianceResultId', '=', 'r.Id')
            ->leftJoin('dbo.SnapshotOrderDetails as old', 'old.Id', '=', 'd.PreviousOrderDetailId')
            ->join('dbo.SnapshotOrderDetails as latest', 'latest.Id', '=', 'd.LatestOrderDetailId')
            ->whereNotNull('d.VarianceQty')->whereNotNull('latest.OriginalQty');
        self::constrainComparablePeriodResults($query);
        $query->join('dbo.SnapshotPeriods as dashboard_old_period', 'dashboard_old_period.Id', '=', 'old.SnapshotPeriodId')
            ->join('dbo.SnapshotPeriods as dashboard_new_period', 'dashboard_new_period.Id', '=', 'latest.SnapshotPeriodId')
            ->whereBetween('d.SrIssueDate', $scope)
            ->whereColumn('dashboard_old_period.SrIssueDate', 'dashboard_new_period.SrIssueDate')
            ->where(fn (Builder $period) => $period
                ->whereColumn('dashboard_old_period.EtdPort', 'dashboard_new_period.EtdPort')
                ->orWhere(fn (Builder $empty) => $empty->whereNull('dashboard_old_period.EtdPort')->whereNull('dashboard_new_period.EtdPort')))
            ->whereNotNull('old.OriginalQty');

        return $query->selectRaw("d.SrIssueDate, GROUPING(d.SrIssueDate) AS IsTotal, COUNT_BIG(*) AS Compared,
                SUM(CASE WHEN r.Classification = 'NEW_ORDER' THEN CAST(0 AS decimal(18,3)) ELSE old.OriginalQty END) AS PreviousQty,
                SUM(latest.OriginalQty) AS CurrentQty, SUM(d.VarianceQty) AS Delta")
            ->groupByRaw('GROUPING SETS ((d.SrIssueDate), ())')
            ->havingRaw('COUNT_BIG(*) > 0')
            ->orderBy('d.SrIssueDate')->get();
    }
}
