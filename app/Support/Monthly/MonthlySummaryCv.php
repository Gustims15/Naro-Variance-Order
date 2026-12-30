<?php

namespace App\Support\Monthly;

use App\Support\Exports\ExportRejected;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class MonthlySummaryCv
{
    public const string STATE = 'CASE WHEN summary_cv.MappingCount = 1 THEN 1 WHEN summary_cv.MappingCount > 1 THEN 2 ELSE 0 END';

    public const string ID = 'CASE WHEN summary_cv.MappingCount = 1 THEN summary_cv.CvId ELSE NULL END';

    public const string CODE = 'CASE WHEN summary_cv.MappingCount = 1 THEN summary_cv.CvCode ELSE NULL END';

    /** Attach at most one mapping result per product, before grouping quantities. */
    public static function join(Builder $products): Builder
    {
        $pairs = (clone $products)->whereNotNull('v.CvVersionId')
            ->select(['v.CvVersionId', 'p.ProductNo'])->distinct();
        $mappings = DB::query()->fromSub($pairs, 'eligible_cv')
            ->join('dbo.CvVersions as bound_cv', 'bound_cv.Id', '=', 'eligible_cv.CvVersionId')
            ->join('dbo.CvMappings as mapping', 'mapping.ProductNo', '=', 'eligible_cv.ProductNo')
            ->join('dbo.CvVersions as opened', 'opened.Id', '=', 'mapping.FromVersionId')
            ->leftJoin('dbo.CvVersions as closed', 'closed.Id', '=', 'mapping.ToVersionId')
            ->join('dbo.MasterCvs as master', 'master.Id', '=', 'mapping.CvId')
            ->whereColumn('opened.VersionNumber', '<=', 'bound_cv.VersionNumber')
            ->where(function (Builder $query): void {
                $query->whereNull('closed.Id')->orWhereColumn('closed.VersionNumber', '>', 'bound_cv.VersionNumber');
            })
            ->groupBy('eligible_cv.CvVersionId', 'eligible_cv.ProductNo')
            ->select(['eligible_cv.CvVersionId', 'eligible_cv.ProductNo'])
            ->selectRaw('COUNT(DISTINCT mapping.CvId) AS MappingCount, MIN(mapping.CvId) AS CvId, MIN(master.CvCode) AS CvCode');

        return $products->leftJoinSub($mappings, 'summary_cv', function ($join): void {
            $join->on('summary_cv.CvVersionId', '=', 'v.CvVersionId')->on('summary_cv.ProductNo', '=', 'p.ProductNo');
        });
    }

    public static function filter(Builder $query, array $cvIds): void
    {
        if ($cvIds !== []) {
            $query->where('summary_cv.MappingCount', 1)->whereIntegerInRaw('summary_cv.CvId', $cvIds);
        }
    }

    public static function bindings(array $snapshots): array
    {
        $bindings = [];
        foreach ($snapshots as $snapshot) {
            if (! isset($snapshot['SnapshotVersionId']) || ! array_key_exists('CvVersionId', $snapshot)
                || array_key_exists($snapshot['SnapshotVersionId'], $bindings)) {
                throw new ExportRejected('Binding CV snapshot tidak lengkap. Silakan export ulang.');
            }
            $bindings[$snapshot['SnapshotVersionId']] = $snapshot['CvVersionId'];
        }

        return $bindings;
    }

    /** Called while holding the shared CV version lock, before reading quantities. */
    public static function verifyBindings(array $versions, mixed $expected): void
    {
        if (! is_array($expected) || count($expected) !== count($versions)) {
            throw new ExportRejected('Binding CV snapshot tidak lengkap. Silakan export ulang.');
        }
        // Rebinding also holds a shared CV lock; hold the snapshot rows until aggregation finishes.
        $actual = DB::table('dbo.SnapshotVersions')->whereIntegerInRaw('Id', $versions)
            ->sharedLock()->pluck('CvVersionId', 'Id');
        foreach ($versions as $id) {
            if (! $actual->has($id) || ! array_key_exists($id, $expected)
                || ($actual[$id] === null ? null : (int) $actual[$id]) !== $expected[$id]) {
                throw new ExportRejected('Mapping CV snapshot berubah. Silakan export ulang.');
            }
        }
    }
}
