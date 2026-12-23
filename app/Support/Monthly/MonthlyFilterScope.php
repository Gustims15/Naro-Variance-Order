<?php

namespace App\Support\Monthly;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Read-only lookup scope; never use for workbook generation. */
final class MonthlyFilterScope
{
    public static function query(array $filters): Builder
    {
        $summary = MonthlyReportFilter::isSummary($filters);
        $productOption = in_array($filters['kind'] ?? '', ['families', 'cvs'], true);

        if ($productOption) {
            // Keep one row per eligible product, not product x period.
            $query = self::worksheets($filters)
                ->join('dbo.SnapshotProducts as p', 'p.SnapshotWorksheetId', '=', 'worksheet.Id');
            self::family($query, $filters);

            $periods = self::periods($filters, $summary)
                ->selectRaw('1')
                ->whereColumn('period.SnapshotWorksheetId', 'p.SnapshotWorksheetId');
            if (! $summary) {
                self::detailExists($periods);
            }

            return $query->whereExists($periods);
        }

        // CarMaker, CarLane, year/month/period: qualifying products are an
        // existence condition, not rows to multiply and DISTINCT afterwards.
        $query = self::periods($filters, $summary);
        $products = DB::table('dbo.SnapshotProducts as p')->selectRaw('1')
            ->whereColumn('p.SnapshotWorksheetId', 'worksheet.Id');
        self::family($products, $filters);
        if (! $summary) {
            self::detailExists($products);
        }

        return $query->whereExists($products);
    }

    private static function worksheets(array $filters): Builder
    {
        $query = DB::table('dbo.SnapshotWorksheets as worksheet')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'worksheet.SnapshotVersionId')
            ->join('dbo.Snapshots as s', 's.Id', '=', 'v.SnapshotId')
            ->join('dbo.ImportBatches as b', 'b.Id', '=', 'v.ImportBatchId')
            ->where('v.IsActive', true)
            ->where('v.IsDeleted', false)
            ->where('b.IsDeleted', false)
            ->where('b.Status', 'COMPLETED');

        foreach (['customer_ids' => 'v.CarMakerId', 'model_ids' => 'worksheet.CarModelId'] as $name => $column) {
            if (! empty($filters[$name])) {
                $query->whereIntegerInRaw($column, $filters[$name]);
            }
        }

        return $query;
    }

    private static function periods(array $filters, bool $summary): Builder
    {
        $query = self::worksheets($filters)
            ->join('dbo.SnapshotPeriods as period', 'period.SnapshotWorksheetId', '=', 'worksheet.Id')
            ->whereNotNull('period.TimeChartYear')
            ->whereNotNull('period.TimeChartMonth');

        // Reuse the rules used by the original report data provider; no
        // fallback to calendar month or inclusion of ambiguous anchors.
        if ($summary) {
            MonthlyReportDataProvider::applySummaryCycle($query);
            if (isset($filters['start_period'], $filters['end_period'])) {
                $query->whereRaw('(period.TimeChartYear * 100 + period.TimeChartMonth) BETWEEN ? AND ?', [
                    (int) str_replace('-', '', $filters['start_period']),
                    (int) str_replace('-', '', $filters['end_period']),
                ]);
            }

            return $query;
        }

        MonthlyReportDataProvider::applyReportCycle($query);
        $year = $filters['time_chart_year'] ?? (isset($filters['start_period']) ? (int) substr($filters['start_period'], 0, 4) : null);
        $month = $filters['time_chart_month'] ?? (isset($filters['start_period']) ? (int) substr($filters['start_period'], 5, 2) : null);
        if ($year !== null) {
            $query->where('period.TimeChartYear', (int) $year);
        }
        if ($month !== null) {
            $query->where('period.TimeChartMonth', (int) $month);
        }

        return $query;
    }

    private static function family(Builder $query, array $filters): void
    {
        if (! empty($filters['families'])) {
            $query->whereIn('p.Family', $filters['families']);
        }
    }

    private static function detailExists(Builder $query): void
    {
        $query->whereExists(function (Builder $detail): void {
            $detail->selectRaw('1')->from('dbo.SnapshotOrderDetails as detail')
                ->whereColumn('detail.SnapshotPeriodId', 'period.Id')
                ->whereColumn('detail.SnapshotProductId', 'p.Id')
                ->whereColumn('detail.SnapshotWorksheetId', 'worksheet.Id');
        });
    }
}
