<?php

namespace App\Support\Monthly;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class MonthlySummaryOptions
{
    /** Discover eligible worksheets without joining products to every order period. */
    public static function worksheets(array $filters): Builder
    {
        $query = DB::table('dbo.SnapshotWorksheets as worksheet')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'worksheet.SnapshotVersionId')
            ->join('dbo.Snapshots as s', 's.Id', '=', 'v.SnapshotId')
            ->join('dbo.ImportBatches as b', 'b.Id', '=', 'v.ImportBatchId')
            ->join('dbo.SnapshotPeriods as period', 'period.SnapshotWorksheetId', '=', 'worksheet.Id')
            ->where('v.IsActive', true)->where('v.IsDeleted', false)
            ->where('b.IsDeleted', false)->where('b.Status', 'COMPLETED');

        if (! empty($filters['customer_ids'])) {
            $query->whereIntegerInRaw('v.CarMakerId', $filters['customer_ids']);
        }
        if (! empty($filters['model_ids'])) {
            $query->whereIntegerInRaw('worksheet.CarModelId', $filters['model_ids']);
        }
        MonthlyReportDataProvider::applySummaryCycle($query);

        return $query->whereRaw('(period.TimeChartYear * 100 + period.TimeChartMonth) BETWEEN ? AND ?', [
            (int) str_replace('-', '', $filters['start_period']),
            (int) str_replace('-', '', $filters['end_period']),
        ])->distinct()->select(['worksheet.Id as WorksheetId', 'v.Id as VersionId']);
    }
}
