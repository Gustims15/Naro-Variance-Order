<?php

namespace App\Support\Exports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ExportScope
{
    public static function identities(array $filters): Builder
    {
        $current = DB::table('dbo.SnapshotProducts as source')
            ->join('dbo.SnapshotWorksheets as worksheet', 'worksheet.Id', '=', 'source.SnapshotWorksheetId')
            ->select(['worksheet.SnapshotVersionId', 'worksheet.CarModelId', 'source.ProductNo', 'source.Family']);
        $previous = DB::table('dbo.VarianceResults as result')
            ->join('dbo.VarianceRuns as run', 'run.Id', '=', 'result.VarianceRunId')
            ->join('dbo.SnapshotProducts as source', 'source.Id', '=', 'result.PreviousProductId')
            ->join('dbo.SnapshotWorksheets as worksheet', 'worksheet.Id', '=', 'source.SnapshotWorksheetId')
            ->where('run.IsCurrent', true)->where('run.Status', 'COMPLETED')->whereNull('result.LatestProductId')
            ->select(['run.LatestVersionId as SnapshotVersionId', 'worksheet.CarModelId', 'source.ProductNo', 'source.Family']);
        $query = DB::query()->fromSub($current->unionAll($previous), 'p')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'p.SnapshotVersionId')
            ->join('dbo.Snapshots as s', 's.Id', '=', 'v.SnapshotId')
            ->join('dbo.ImportBatches as b', 'b.Id', '=', 'v.ImportBatchId')
            ->where('v.IsActive', true)->where('v.IsDeleted', false)->where('b.IsDeleted', false)->where('b.Status', 'COMPLETED');
        foreach (['customer_ids' => 'v.CarMakerId', 'model_ids' => 'p.CarModelId'] as $key => $column) {
            if (! empty($filters[$key])) {
                $query->whereIntegerInRaw($column, $filters[$key]);
            }
        }
        if (! empty($filters['families'])) {
            $query->whereIn('p.Family', $filters['families']);
        }
        if (! empty($filters['start_date'])) {
            $query->where('s.SnapshotDate', '>=', $filters['start_date']);
        }
        if (! empty($filters['end_date'])) {
            $query->where('s.SnapshotDate', '<=', $filters['end_date']);
        }
        if (($filters['mode'] ?? null) === 'products') {
            $query->whereRaw('p.ProductNo IN (SELECT CAST(value AS varchar(100)) COLLATE Latin1_General_100_BIN2_UTF8 FROM OPENJSON(?))',
                [json_encode($filters['product_nos'], JSON_THROW_ON_ERROR)]);
        }
        if (($filters['mode'] ?? null) === 'cv') {
            self::withCv($query)->whereIntegerInRaw('mapping.CvId', $filters['cv_ids']);
        }

        return $query;
    }

    public static function withCv(Builder $query): Builder
    {
        return $query->join('dbo.CvVersions as bound', 'bound.Id', '=', 'v.CvVersionId')
            ->join('dbo.CvMappings as mapping', 'mapping.ProductNo', '=', 'p.ProductNo')
            ->join('dbo.CvVersions as opened', 'opened.Id', '=', 'mapping.FromVersionId')
            ->leftJoin('dbo.CvVersions as closed', 'closed.Id', '=', 'mapping.ToVersionId')
            ->join('dbo.MasterCvs as cv', 'cv.Id', '=', 'mapping.CvId')
            ->whereColumn('opened.VersionNumber', '<=', 'bound.VersionNumber')
            ->where(fn ($q) => $q->whereNull('closed.Id')->orWhereColumn('closed.VersionNumber', '>', 'bound.VersionNumber'));
    }
}
