<?php

namespace App\Support\Variance;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class VarianceRead
{
    private function current(int $carmakerId, int $versionId): Builder
    {
        return DB::table('dbo.VarianceRuns as run')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'run.LatestVersionId')
            ->join('dbo.ImportBatches as b', 'b.Id', '=', 'v.ImportBatchId')
            ->where('v.CarMakerId', $carmakerId)->where('v.Id', $versionId)
            ->where('v.IsActive', true)->where('v.IsDeleted', false)
            ->where('b.IsDeleted', false)->where('b.Status', 'COMPLETED')
            ->where('run.IsCurrent', true)->where('run.Status', 'COMPLETED')
            ->where('run.AlgorithmVersion', VarianceScheduling::ALGORITHM);
    }

    public function details(User $actor, int $carmakerId, int $versionId): Builder
    {
        Gate::forUser($actor)->authorize(Permission::ViewDashboard->value);

        return $this->current($carmakerId, $versionId)
            ->join('dbo.VarianceResults as r', 'r.VarianceRunId', '=', 'run.Id')
            ->join('dbo.VarianceDetails as d', 'd.VarianceResultId', '=', 'r.Id')
            ->leftJoin('dbo.SnapshotOrderDetails as old', 'old.Id', '=', 'd.PreviousOrderDetailId')
            ->leftJoin('dbo.SnapshotOrderDetails as new', 'new.Id', '=', 'd.LatestOrderDetailId')
            ->select(['r.Id as ResultId', 'r.Classification', 'r.ReviewReason', 'd.SrIssueDate',
                'd.ComparisonStatus', 'd.PreviousOrderDetailId', 'd.LatestOrderDetailId', 'd.VarianceQty', 'd.VarianceCum',
                'old.OriginalQty as PreviousQty', 'new.OriginalQty as LatestQty',
                'old.OriginalCum as PreviousCum', 'new.OriginalCum as LatestCum',
                'old.CumValidationStatus as PreviousCumStatus', 'new.CumValidationStatus as LatestCumStatus'])
            ->selectRaw("CASE WHEN r.Classification = 'NEW_ORDER' THEN CAST(0 AS decimal(18,3)) ELSE old.OriginalQty END AS ComparisonPreviousQty")
            ->selectRaw("CASE WHEN d.SrIssueDate <= run.ActualUntilDate THEN 'ACTUAL' ELSE 'FORECAST' END AS Segment");
    }

    public function aggregate(User $actor, int $carmakerId, int $versionId): array
    {
        Gate::forUser($actor)->authorize(Permission::ViewDashboard->value);

        return DB::transaction(function () use ($actor, $carmakerId, $versionId): array {
            VarianceLock::acquire($carmakerId, exclusive: false);

            return $this->aggregateLocked($actor, $carmakerId, $versionId);
        }, 3);
    }

    private function aggregateLocked(User $actor, int $carmakerId, int $versionId): array
    {
        $classifications = $this->current($carmakerId, $versionId)
            ->join('dbo.VarianceResults as r', 'r.VarianceRunId', '=', 'run.Id')
            ->select('r.Classification')->selectRaw('COUNT(*) AS Products')
            ->groupBy('r.Classification')->get();

        $expectedProducts = (int) $classifications->sum('Products');
        $periods = DB::query()->fromSub($this->details($actor, $carmakerId, $versionId), 'periods')
            ->select(['SrIssueDate', 'Segment'])
            ->selectRaw('COUNT(*) AS Products, COUNT(VarianceQty) AS ComparedQty, COUNT(VarianceCum) AS ComparedCum');
        foreach (['PreviousQty', 'ComparisonPreviousQty', 'LatestQty', 'VarianceQty', 'VarianceCum'] as $metric) {

            $periods->selectRaw("COUNT([$metric]) AS [{$metric}Available],
                CASE WHEN COUNT([$metric]) = ? THEN SUM([$metric]) END AS [$metric],
                CAST(CASE WHEN COUNT([$metric]) = ? THEN 1 ELSE 0 END AS bit) AS [{$metric}Complete]",
                [$expectedProducts, $expectedProducts]);
        }
        $periods = $periods->groupBy('SrIssueDate', 'Segment')->orderBy('SrIssueDate')->get();

        return ['run' => $this->current($carmakerId, $versionId)->first(['run.Id', 'run.PreviousVersionId',
            'run.LatestVersionId', 'run.ActualUntilDate', 'run.AlgorithmVersion']),
            'expected_products_per_period' => $expectedProducts,
            'classifications' => $classifications, 'periods' => $periods];
    }
}
