<?php

namespace App\Support\Monthly;

use App\Models\User;
use App\Support\Cv\CvVersionLock;
use App\Support\Exports\ExportRejected;
use App\Support\Variance\VarianceLock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class MonthlySummaryDataProvider
{
    public function aggregate(User $actor, array $input): array
    {
        $filter = MonthlyReportFilter::fromArray($input);
        $filter->authorize($actor);
        $values = $filter->values;
        $versions = $values['snapshot_version_ids'];
        if (! MonthlyReportFilter::isSummary($values) || count($values['customer_ids']) !== 1 || $versions === []) {
            throw new ExportRejected('Monthly Summary requires a pinned CarMaker and snapshots.');
        }

        $withCv = MonthlyReportFilter::summaryUsesCv($values);

        return DB::transaction(function () use ($values, $versions, $withCv, $input): array {
            $started = hrtime(true);
            if ($withCv) {
                CvVersionLock::acquire(DB::connection(), exclusive: false);
                MonthlySummaryCv::verifyBindings($versions, $input['snapshot_cv_bindings'] ?? null);
            }
            VarianceLock::acquire($values['customer_ids'][0], exclusive: false);
            $lockMs = (hrtime(true) - $started) / 1e6;
            $timelineStarted = hrtime(true);
            [$timeline, $months, $periodIds, $worksheetIds] = $this->timeline($values, $versions);
            $timelineMs = (hrtime(true) - $timelineStarted) / 1e6;
            if (array_diff($versions, array_map(static fn (object $row): int => (int) $row->VersionId, $timeline)) !== []) {
                throw new ExportRejected('A pinned Monthly Summary snapshot is no longer available.');
            }
            $totalsStarted = hrtime(true);
            $sqlNs = 0;
            $totalRows = 0;
            $totals = $this->timedTotals($this->totals($values, $versions, $periodIds, $worksheetIds), $sqlNs, $totalRows);
            $groups = MonthlySummaryRows::assemble($timeline, $totals, $months, $withCv);
            if ($groups === []) {
                throw new ExportRejected('Tidak ada data Monthly Summary sesuai filter.');
            }

            Log::info('Monthly Summary aggregate timing.', [
                'summary_provider' => 'v6.1',
                'query_mode' => $withCv ? 'family_cv_v6' : 'family_v5',
                'with_cv' => $withCv,
                'snapshot_count' => count($versions),
                'timeline_count' => count($timeline),
                'month_count' => count($months),
                'group_count' => count($groups),
                'lock_ms' => round($lockMs, 3),
                'timeline_ms' => round($timelineMs, 3),
                'eligible_period_count' => count($periodIds),
                'eligible_worksheet_count' => count($worksheetIds),
                'total_rows' => $totalRows,
                'sql_fetch_ms' => round($sqlNs / 1e6, 3),
                'totals_and_assembly_ms' => round((hrtime(true) - $totalsStarted) / 1e6, 3),
                'total_ms' => round((hrtime(true) - $started) / 1e6, 3),
                'peak_allocated_bytes' => memory_get_peak_usage(true),
            ]);

            return ['months' => $months, 'groups' => $groups, ...($withCv ? ['with_cv' => true] : [])];
        }, 3);
    }

    private function periodQuery(array $filters, array $versions): Builder
    {
        $query = DB::table('dbo.SnapshotPeriods as period')
            ->join('dbo.SnapshotWorksheets as w', 'w.Id', '=', 'period.SnapshotWorksheetId')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'w.SnapshotVersionId')
            ->join('dbo.Snapshots as s', 's.Id', '=', 'v.SnapshotId')
            ->join('dbo.ImportBatches as b', 'b.Id', '=', 'v.ImportBatchId')
            ->whereIntegerInRaw('v.Id', $versions)->where('v.CarMakerId', $filters['customer_ids'][0])
            ->where('v.IsDeleted', false)->where('b.IsDeleted', false)->where('b.Status', 'COMPLETED')
            ->whereBetween('period.TimeChartMonth', [1, 12])->where('period.TimeChartYear', '>=', 1);
        if ($filters['model_ids'] !== []) {
            $query->whereIntegerInRaw('w.CarModelId', $filters['model_ids']);
        }
        MonthlyReportDataProvider::applySummaryCycle($query, 'w');

        return $query->whereRaw('(period.TimeChartYear * 100 + period.TimeChartMonth) BETWEEN ? AND ?', [
            (int) str_replace('-', '', $filters['start_period']),
            (int) str_replace('-', '', $filters['end_period']),
        ])->distinct()
            ->select(['w.CarModelId as ModelId', 'v.Id as VersionId', 's.SnapshotDate',
                'summary_anchor.CycleWeek', 'period.TimeChartYear', 'period.TimeChartMonth',
                'period.Id as PeriodId', 'w.Id as WorksheetId'])
            ->selectRaw('summary_anchor.CycleYear * 100 + summary_anchor.CycleMonth AS HorizonStart');
    }

    private function timeline(array $filters, array $versions): array
    {
        $periods = $this->periodQuery($filters, $versions)->get()->all();
        [$timeline, $months] = MonthlySummaryRows::timelineFromPeriods($periods);

        return [
            $timeline, $months,
            array_values(array_unique(array_map(static fn (object $row): int => (int) $row->PeriodId, $periods))),
            array_values(array_unique(array_map(static fn (object $row): int => (int) $row->WorksheetId, $periods))),
        ];
    }

    private function restrictIds(Builder $query, string $column, array $ids): void
    {
        if (count($ids) <= 1000) {
            $query->whereIntegerInRaw($column, $ids);
        } else {
            $query->whereRaw($column.' IN (SELECT CONVERT(int, [value]) FROM OPENJSON(?))', [
                json_encode(array_values($ids), JSON_THROW_ON_ERROR),
            ]);
        }
    }

    private function products(array $filters, array $versions, array $worksheetIds): Builder
    {
        $query = DB::table('dbo.SnapshotProducts as p')
            ->join('dbo.SnapshotWorksheets as worksheet', 'worksheet.Id', '=', 'p.SnapshotWorksheetId')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'worksheet.SnapshotVersionId')
            ->join('dbo.Snapshots as s', 's.Id', '=', 'v.SnapshotId')
            ->join('dbo.CarModels as model', 'model.Id', '=', 'worksheet.CarModelId')
            ->where('v.CarMakerId', $filters['customer_ids'][0])
            ->where('v.IsDeleted', false);
        $this->restrictIds($query, 'v.Id', $versions);
        $this->restrictIds($query, 'p.SnapshotWorksheetId', $worksheetIds);
        if ($filters['families'] !== []) {
            if (MonthlyReportFilter::summaryUsesCv($filters)) {
                $query->whereRaw('p.Family IN (SELECT [value] FROM OPENJSON(?))', [json_encode($filters['families'], JSON_THROW_ON_ERROR)]);
            } else {
                $query->whereIn('p.Family', $filters['families']);
            }
        }
        if (MonthlyReportFilter::summaryUsesCv($filters)) {
            MonthlySummaryCv::join($query);
            MonthlySummaryCv::filter($query, $filters['cv_ids']);
        }
        $query->groupBy('worksheet.CarModelId', 'model.CarModelName', 'p.Family', 'v.Id', 's.SnapshotDate')
            ->select(['worksheet.CarModelId as ModelId', 'model.CarModelName', 'p.Family',
                'v.Id as VersionId', 's.SnapshotDate']);
        if (MonthlyReportFilter::summaryUsesCv($filters)) {
            $query->groupByRaw(MonthlySummaryCv::STATE.', '.MonthlySummaryCv::ID.', '.MonthlySummaryCv::CODE)
                ->selectRaw(MonthlySummaryCv::STATE.' AS CvState, '.MonthlySummaryCv::ID.' AS CvId, '.MonthlySummaryCv::CODE.' AS CvCode');
        }

        return $query;
    }

    private function totals(array $filters, array $versions, array $periodIds, array $worksheetIds): Builder
    {
        if (MonthlyReportFilter::summaryUsesCv($filters)) {
            return $this->cvTotals($filters, $versions, $periodIds, $worksheetIds);
        }

        $products = $this->products($filters, $versions, $worksheetIds);
        $productCounts = (clone $products)->addSelect('worksheet.Id as WorksheetId')
            ->groupBy('worksheet.Id')->selectRaw('COUNT_BIG(*) AS ProductCount');

        $periodCounts = DB::table('dbo.SnapshotPeriods as period')
            ->select(['period.SnapshotWorksheetId', 'period.TimeChartYear', 'period.TimeChartMonth'])
            ->groupBy('period.SnapshotWorksheetId', 'period.TimeChartYear', 'period.TimeChartMonth')
            ->selectRaw('COUNT_BIG(*) AS PeriodCount');
        $this->restrictIds($periodCounts, 'period.Id', $periodIds);

        $groupColumns = ['ModelId', 'CarModelName', 'Family', 'VersionId', 'SnapshotDate',
            'TimeChartYear', 'TimeChartMonth'];

        $expected = DB::query()->fromSub($productCounts, 'product_counts')
            ->joinSub($periodCounts, 'period_counts', 'period_counts.SnapshotWorksheetId', '=', 'product_counts.WorksheetId')
            ->select(['product_counts.ModelId', 'product_counts.CarModelName', 'product_counts.Family',
                'product_counts.VersionId', 'product_counts.SnapshotDate',
                'period_counts.TimeChartYear', 'period_counts.TimeChartMonth'])
            ->selectRaw('CAST(NULL AS decimal(38,3)) AS Qty, product_counts.ProductCount * period_counts.PeriodCount AS TotalDetails, CAST(0 AS bigint) AS KnownDetails');

        $actual = (clone $products)
            ->join('dbo.SnapshotOrderDetails as detail', function ($join): void {
                $join->on('detail.SnapshotProductId', '=', 'p.Id')
                    ->on('detail.SnapshotWorksheetId', '=', 'worksheet.Id');
            })
            ->join('dbo.SnapshotPeriods as period', function ($join): void {
                $join->on('period.Id', '=', 'detail.SnapshotPeriodId')
                    ->on('period.SnapshotWorksheetId', '=', 'worksheet.Id');
            })
            ->whereNotNull('detail.OriginalQty')
            ->groupBy('period.TimeChartYear', 'period.TimeChartMonth')
            ->addSelect(['period.TimeChartYear', 'period.TimeChartMonth'])
            ->selectRaw('SUM(detail.OriginalQty) AS Qty, CAST(0 AS bigint) AS TotalDetails, COUNT_BIG(*) AS KnownDetails');
        $this->restrictIds($actual, 'detail.SnapshotPeriodId', $periodIds);
        $this->restrictIds($actual, 'detail.SnapshotWorksheetId', $worksheetIds);

        return DB::query()->fromSub($expected->unionAll($actual), 'summary_totals')
            ->select($groupColumns)->groupBy(...$groupColumns)
            ->selectRaw('SUM(Qty) AS Qty, SUM(TotalDetails) AS TotalDetails, SUM(KnownDetails) AS KnownDetails')
            ->orderBy('ModelId')->orderBy('Family')->orderBy('SnapshotDate');
    }

    private function cvTotals(array $filters, array $versions, array $periodIds, array $worksheetIds): Builder
    {
        $slots = DB::table('dbo.SnapshotPeriods as slot')
            ->select(['slot.SnapshotWorksheetId', 'slot.TimeChartYear', 'slot.TimeChartMonth'])
            ->groupBy('slot.SnapshotWorksheetId', 'slot.TimeChartYear', 'slot.TimeChartMonth')
            ->selectRaw('COUNT_BIG(*) AS PeriodCount');
        $this->restrictIds($slots, 'slot.Id', $periodIds);

        $amounts = DB::table('dbo.SnapshotOrderDetails as detail')
            ->join('dbo.SnapshotPeriods as period', function ($join): void {
                $join->on('period.Id', '=', 'detail.SnapshotPeriodId')
                    ->on('period.SnapshotWorksheetId', '=', 'detail.SnapshotWorksheetId');
            })
            ->whereNotNull('detail.OriginalQty')
            ->select(['detail.SnapshotWorksheetId', 'detail.SnapshotProductId', 'period.TimeChartYear', 'period.TimeChartMonth'])
            ->groupBy('detail.SnapshotWorksheetId', 'detail.SnapshotProductId', 'period.TimeChartYear', 'period.TimeChartMonth')
            ->selectRaw('SUM(detail.OriginalQty) AS Qty, COUNT_BIG(*) AS KnownDetails');
        $this->restrictIds($amounts, 'detail.SnapshotPeriodId', $periodIds);
        $this->restrictIds($amounts, 'detail.SnapshotWorksheetId', $worksheetIds);

        return $this->products($filters, $versions, $worksheetIds)
            ->joinSub($slots, 'month_slots', 'month_slots.SnapshotWorksheetId', '=', 'worksheet.Id')
            ->leftJoinSub($amounts, 'monthly_qty', function ($join): void {
                $join->on('monthly_qty.SnapshotProductId', '=', 'p.Id')
                    ->on('monthly_qty.SnapshotWorksheetId', '=', 'worksheet.Id')
                    ->on('monthly_qty.TimeChartYear', '=', 'month_slots.TimeChartYear')
                    ->on('monthly_qty.TimeChartMonth', '=', 'month_slots.TimeChartMonth');
            })
            ->addSelect(['month_slots.TimeChartYear', 'month_slots.TimeChartMonth'])
            ->groupBy('month_slots.TimeChartYear', 'month_slots.TimeChartMonth')
            ->selectRaw('SUM(monthly_qty.Qty) AS Qty, SUM(month_slots.PeriodCount) AS TotalDetails,
                COALESCE(SUM(monthly_qty.KnownDetails), CAST(0 AS bigint)) AS KnownDetails')
            ->orderBy('worksheet.CarModelId')->orderBy('p.Family')->orderBy('s.SnapshotDate');
    }

    private function timedTotals(Builder $query, int &$sqlNs, int &$totalRows): iterable
    {
        $started = hrtime(true);
        foreach ($query->cursor() as $row) {
            $sqlNs += hrtime(true) - $started;
            $totalRows++;
            yield $row;
            $started = hrtime(true);
        }
        $sqlNs += hrtime(true) - $started;
    }
}
