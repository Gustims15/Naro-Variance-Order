<?php

namespace App\Support\Monthly;

use App\Models\User;
use App\Support\Exports\ExportRejected;
use App\Support\Cv\CvVersionLock;
use App\Support\Variance\VarianceLock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class MonthlySummaryDataProvider
{
    public function aggregate(User $actor, array $input): array
    {
        $filter = MonthlyReportFilter::fromArray($input);
        $filter->authorize($actor);
        $values = $filter->values;
        $versions = $values['snapshot_version_ids'];
        if (! isset($values['summary_grouping']) || count($values['customer_ids']) !== 1 || $versions === []) {
            throw new ExportRejected('Monthly Summary requires a pinned CarMaker and grouping.');
        }

        return DB::transaction(function () use ($values, $versions, $input): array {
            // Hold the same lock order as manifest creation. A CV rebind after
            // submission must not silently change a Family & CV report.
            if ($values['summary_grouping'] === 'family_cv') {
                CvVersionLock::acquire(DB::connection(), true);
                if (isset($input['snapshot_cv_bindings'])) {
                    $bindings = DB::table('dbo.SnapshotVersions')->whereIntegerInRaw('Id', $versions)
                        ->pluck('CvVersionId', 'Id')->all();
                    foreach ($versions as $version) {
                        if (! array_key_exists($version, $bindings)
                            || ! array_key_exists($version, $input['snapshot_cv_bindings'])
                            || ($bindings[$version] === null ? null : (int) $bindings[$version])
                                !== $input['snapshot_cv_bindings'][$version]) {
                            throw new ExportRejected('Mapping CV snapshot berubah. Silakan export ulang.');
                        }
                    }
                }
            }
            VarianceLock::acquire($values['customer_ids'][0]);
            [$timeline, $months] = $this->timeline($values, $versions);
            if (array_diff($versions, array_map(static fn (object $row): int => (int) $row->VersionId, $timeline)) !== []) {
                throw new ExportRejected('A pinned Monthly Summary snapshot is no longer available.');
            }
            $totals = $this->totals($values, $versions)->cursor();
            $groups = MonthlySummaryRows::assemble($timeline, $totals, $months);
            if ($groups === []) {
                throw new ExportRejected('Tidak ada data Monthly Summary sesuai filter.');
            }

            return ['months' => $months, 'groups' => $groups, 'with_cv' => $values['summary_grouping'] === 'family_cv'];
        }, 3);
    }

    private function timeline(array $filters, array $versions): array
    {
        // The cycle is anchored to the SR Issue Date of this snapshot,
        // not the oldest (historical) TIME CHART month in its worksheet.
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
        $periods = $query->whereRaw('(period.TimeChartYear * 100 + period.TimeChartMonth) BETWEEN ? AND ?', [
            (int) str_replace('-', '', $filters['start_period']),
            (int) str_replace('-', '', $filters['end_period']),
        ])->distinct()
            ->select(['w.CarModelId as ModelId', 'v.Id as VersionId', 's.SnapshotDate',
                'summary_anchor.CycleWeek', 'period.TimeChartYear', 'period.TimeChartMonth'])
            ->selectRaw('summary_anchor.CycleYear * 100 + summary_anchor.CycleMonth AS HorizonStart')
            ->get()->all();

        return MonthlySummaryRows::timelineFromPeriods($periods);
    }

    private function totals(array $filters, array $versions): Builder
    {
        $query = MonthlyReportDataProvider::monthlyOrderRows($filters, [], $versions)
            ->join('dbo.CarModels as model', 'model.Id', '=', 'worksheet.CarModelId')
            ->groupBy('worksheet.CarModelId', 'model.CarModelName', 'p.Family', 'v.Id', 's.SnapshotDate',
                'period.TimeChartYear', 'period.TimeChartMonth')
            ->select(['worksheet.CarModelId as ModelId', 'model.CarModelName', 'p.Family',
                'v.Id as VersionId', 's.SnapshotDate', 'period.TimeChartYear', 'period.TimeChartMonth'])
            // Confirmed business rule: include every original imported product row,
            // including duplicate Product Nos. SQL SUM ignores only NULL Qty.
            // CV joins must still have exactly one result per version/product no.
            ->selectRaw('SUM(detail.OriginalQty) AS Qty, COUNT_BIG(*) AS TotalDetails, COUNT_BIG(detail.OriginalQty) AS KnownDetails');

        if ($filters['summary_grouping'] === 'family_cv') {
            $state = 'CASE WHEN strict_cv.CvMappingCount = 1 THEN 1 WHEN strict_cv.CvMappingCount > 1 THEN 2 ELSE 0 END';
            $id = 'CASE WHEN strict_cv.CvMappingCount = 1 THEN strict_cv.CvId ELSE NULL END';
            $code = 'CASE WHEN strict_cv.CvMappingCount = 1 THEN strict_cv.CvCode ELSE NULL END';
            $query->leftJoinSub(MonthlyReportDataProvider::strictMappings($filters['customer_ids'], $versions),
                'strict_cv', function ($join): void {
                    $join->on('strict_cv.SnapshotVersionId', '=', 'v.Id')->on('strict_cv.ProductNo', '=', 'p.ProductNo');
                })
                ->groupByRaw("$state, $id, $code")
                ->selectRaw("$state AS CvState, $id AS CvId, $code AS CvCode");

            if ($filters['cv_ids'] !== []) {
                $query->where('strict_cv.CvMappingCount', 1)->whereIntegerInRaw('strict_cv.CvId', $filters['cv_ids']);
            }
        } else {
            $query->selectRaw('0 AS CvState, NULL AS CvId, NULL AS CvCode');
        }

        return $query->orderBy('worksheet.CarModelId')->orderBy('p.Family')->orderBy('s.SnapshotDate');
    }
}
