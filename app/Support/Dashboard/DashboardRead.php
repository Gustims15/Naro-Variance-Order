<?php

namespace App\Support\Dashboard;

use App\Models\Customer;
use App\Support\Exports\ExcelReportNumbers;
use App\Support\Variance\VarianceLock;
use App\Support\Variance\VarianceScheduling;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class DashboardRead
{
    private function versions(?int $customer, ?int $model): Builder
    {
        $query = DB::table('dbo.SnapshotVersions as v')
            ->join('dbo.Snapshots as s', 's.Id', '=', 'v.SnapshotId')
            ->join('dbo.ImportBatches as b', 'b.Id', '=', 'v.ImportBatchId')
            ->where('v.IsActive', true)->where('v.IsDeleted', false)
            ->where('b.IsDeleted', false)->where('b.Status', 'COMPLETED')
            ->whereIn('v.CustomerId', Customer::query()->availableForReporting()->select('Id'));

        if ($customer !== null) {
            $query->where('v.CustomerId', $customer);
        }
        if ($model !== null) {
            $query->whereExists(function (Builder $worksheets) use ($model): void {
                $worksheets->selectRaw('1')->from('dbo.SnapshotWorksheets as w')
                    ->whereColumn('w.SnapshotVersionId', 'v.Id')->where('w.CarModelId', $model);
            });
        }

        return $query;
    }

    public function periods(?int $customer, ?int $model): array
    {
        return $this->versions($customer, $model)
            ->distinct()->orderByDesc('s.SnapshotDate')->pluck('s.SnapshotDate')
            ->map(static fn ($date): string => CarbonImmutable::parse($date)->startOfWeek(CarbonImmutable::MONDAY)->toDateString())
            ->unique()->values()->all();
    }

    public function summary(?int $customer, ?int $model, ?string $week): array
    {
        $periods = $this->periods($customer, $model);
        $week ??= $periods[0] ?? null;
        $empty = [
            'periods' => $periods, 'week' => $week,
            'snapshot_count' => 0, 'ready_count' => 0,
            'total_products' => null, 'total_qty' => null,
            'net_variance' => null, 'variance_rate' => null,
            'unavailable_qty_products' => 0,
            'distribution' => [], 'trend' => [], 'models' => [],
            'excluded_results' => 0, 'comparison_sources' => [],
        ];
        if ($week === null || ! in_array($week, $periods, true)) {
            return $empty;
        }

        $end = CarbonImmutable::parse($week)->addWeek()->toDateString();
        $range = $this->versions($customer, $model)
            ->where('s.SnapshotDate', '>=', $week)
            ->where('s.SnapshotDate', '<', $end);
        $customerIds = (clone $range)->distinct()->orderBy('v.CustomerId')->pluck('v.CustomerId')
            ->map(static fn ($id): int => (int) $id)->all();

        if ($customerIds === []) {
            return $empty;
        }

        return DB::transaction(function () use ($range, $customerIds, $model, $empty): array {
            foreach ($customerIds as $id) {
                VarianceLock::acquire($id);
            }

            $versions = (clone $range)->whereIntegerInRaw('v.CustomerId', $customerIds)
                ->join('dbo.Customers as c', 'c.Id', '=', 'v.CustomerId')
                ->orderByDesc('s.SnapshotDate')->orderByDesc('v.Id')
                ->get(['v.Id', 'v.CustomerId', 'v.ActualUntilDate', 's.SnapshotDate', 'c.CustomerName'])
                ->unique('CustomerId')->values();
            if ($versions->isEmpty()) {
                return $empty;
            }
            $versionIds = $versions->pluck('Id')->map(static fn ($id): int => (int) $id)->all();

            $qty = $this->orderTotals($versionIds, $model);
            $total = $qty->first(static fn ($row): bool => (int) $row->IsTotal === 1);
            $models = $qty->filter(static fn ($row): bool => (int) $row->IsTotal === 0)
                ->map(static fn ($row): array => [
                    'name' => $row->CustomerName.' / '.$row->ModelName, 'products' => (int) $row->Products,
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
                    'customer' => $version->CustomerName,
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
                $compared = $this->comparison($results);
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
                'total_products' => (int) ($total->Products ?? 0),
                'total_qty' => isset($total->Qty) ? (string) $total->Qty : null,
                'unavailable_qty_products' => (int) ($total->Unavailable ?? 0),
                'net_variance' => $net, 'variance_rate' => $rate,
                'distribution' => $distribution,
                'trend' => $trend, 'models' => $models, 'excluded_results' => $excluded,
                'comparison_sources' => $comparisonSources,
            ];
        }, 3);
    }

    private function orderTotals(array $versionIds, ?int $model): Collection
    {
        $canonical = DB::table('dbo.SnapshotProducts as p')
            ->join('dbo.SnapshotWorksheets as w', 'w.Id', '=', 'p.SnapshotWorksheetId')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'w.SnapshotVersionId')
            ->whereIntegerInRaw('w.SnapshotVersionId', $versionIds)
            ->whereNull('p.DuplicateOfProductId')
            ->select('v.CustomerId', 'w.CarModelId')
            ->selectRaw('MIN(p.Id) AS ProductId, COUNT_BIG(*) AS Copies')
            ->groupBy('w.SnapshotVersionId', 'v.CustomerId', 'w.CarModelId')
            ->groupByRaw('p.ProductNo COLLATE Latin1_General_100_BIN2_UTF8');

        if ($model !== null) {
            $canonical->where('w.CarModelId', $model);
        }

        $perProduct = DB::query()->fromSub($canonical, 'p')
            ->leftJoin('dbo.SnapshotOrderDetails as d', 'd.SnapshotProductId', '=', 'p.ProductId')
            ->select('p.CustomerId', 'p.CarModelId', 'p.ProductId')
            ->selectRaw('CASE WHEN p.Copies = 1 AND COUNT_BIG(d.Id) > 0
                AND COUNT_BIG(d.Id) = COUNT_BIG(d.OriginalQty)
                THEN SUM(d.OriginalQty) END AS Qty')
            ->groupBy('p.CustomerId', 'p.CarModelId', 'p.ProductId', 'p.Copies');

        return DB::query()->fromSub($perProduct, 'p')
            ->join('dbo.CarModels as m', 'm.Id', '=', 'p.CarModelId')
            ->join('dbo.Customers as c', 'c.Id', '=', 'p.CustomerId')
            ->selectRaw('c.CustomerName, m.Id AS ModelId, m.CarModelName AS ModelName, GROUPING(m.Id) AS IsTotal,
                COUNT_BIG(*) AS Products, COUNT_BIG(*) - COUNT_BIG(p.Qty) AS Unavailable,
                CASE WHEN COUNT_BIG(*) = COUNT_BIG(p.Qty) THEN SUM(p.Qty) END AS Qty')
            ->groupByRaw('GROUPING SETS ((c.Id, c.CustomerName, m.Id, m.CarModelName), ())')
            ->orderBy('c.CustomerName')->orderBy('m.CarModelName')->get();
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

    private function comparison(Builder $results): Collection
    {
        return (clone $results)
            ->join('dbo.VarianceDetails as d', 'd.VarianceResultId', '=', 'r.Id')
            ->leftJoin('dbo.SnapshotOrderDetails as old', 'old.Id', '=', 'd.PreviousOrderDetailId')
            ->join('dbo.SnapshotOrderDetails as latest', 'latest.Id', '=', 'd.LatestOrderDetailId')
            ->whereNotIn('r.Classification', ['BASELINE', 'RETAIN', 'NEEDS_REVIEW'])
            ->whereNotNull('d.VarianceQty')->whereNotNull('latest.OriginalQty')
            ->where(fn (Builder $query) => $query->where('r.Classification', 'NEW_ORDER')->orWhereNotNull('old.OriginalQty'))
            ->selectRaw("d.SrIssueDate, GROUPING(d.SrIssueDate) AS IsTotal, COUNT_BIG(*) AS Compared,
                SUM(CASE WHEN r.Classification = 'NEW_ORDER' THEN CAST(0 AS decimal(18,3)) ELSE old.OriginalQty END) AS PreviousQty,
                SUM(latest.OriginalQty) AS CurrentQty, SUM(d.VarianceQty) AS Delta")
            ->groupByRaw('GROUPING SETS ((d.SrIssueDate), ())')
            ->havingRaw('COUNT_BIG(*) > 0')
            ->orderBy('d.SrIssueDate')->get();
    }
}
