<?php

namespace App\Support\Monthly;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * CV choices for already eligible monthly products only.
 * Mapping membership depends on CvVersionId + ProductNo, not SnapshotVersionId.
 * Do not enumerate mappings for every active snapshot before applying scope.
 */
final class MonthlyCvOptions
{
    public static function query(Builder $eligibleRows): Builder
    {
        $pairs = (clone $eligibleRows)->whereNotNull('v.CvVersionId')
            ->select(['v.CvVersionId', 'p.ProductNo'])->distinct();

        $unambiguous = DB::query()->fromSub($pairs, 'eligible')
            ->join('dbo.CvVersions as bound_cv', 'bound_cv.Id', '=', 'eligible.CvVersionId')
            ->join('dbo.CvMappings as mapping', 'mapping.ProductNo', '=', 'eligible.ProductNo')
            ->join('dbo.CvVersions as opened', 'opened.Id', '=', 'mapping.FromVersionId')
            ->leftJoin('dbo.CvVersions as closed', 'closed.Id', '=', 'mapping.ToVersionId')
            ->join('dbo.MasterCvs as master', 'master.Id', '=', 'mapping.CvId')
            ->whereColumn('opened.VersionNumber', '<=', 'bound_cv.VersionNumber')
            ->where(function (Builder $query): void {
                $query->whereNull('closed.Id')
                    ->orWhereColumn('closed.VersionNumber', '>', 'bound_cv.VersionNumber');
            })
            ->groupBy('eligible.CvVersionId', 'eligible.ProductNo')
            ->havingRaw('COUNT(DISTINCT mapping.CvId) = 1')
            ->selectRaw('MIN(mapping.CvId) AS id, MIN(master.CvCode) AS label');

        return DB::query()->fromSub($unambiguous, 'unique_cv')
            ->select(['unique_cv.id', 'unique_cv.label'])
            ->distinct()->orderBy('unique_cv.label');
    }
}
