<?php

namespace App\Support\Variance;

use App\Enums\ActivityEvent;
use App\Models\Snapshot;
use App\Models\User;
use App\Models\VarianceRun;
use App\Support\Audit\AuditService;
use App\Support\Queue\QueuedOperation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use LogicException;

final class VarianceScheduling
{
    public const string ALGORITHM = 'BE02-4';

    public function __construct(private readonly AuditService $audit) {}

    public function activeVersions(int $carmakerId): Builder
    {
        return DB::table('dbo.SnapshotVersions as v')
            ->join('dbo.Snapshots as s', 's.Id', '=', 'v.SnapshotId')
            ->join('dbo.ImportBatches as b', 'b.Id', '=', 'v.ImportBatchId')
            ->where('v.CarMakerId', $carmakerId)->where('v.IsActive', true)
            ->where('v.IsDeleted', false)->where('b.IsDeleted', false)->where('b.Status', 'COMPLETED');
    }

    public function changed(int $snapshotId, User $actor, bool $includeSuccessor = true): void
    {
        $snapshot = Snapshot::query()->findOrFail($snapshotId);
        VarianceLock::acquire($snapshot->CarMakerId);
        $date = $snapshot->SnapshotDate->toDateString();
        $active = $this->activeVersions($snapshot->CarMakerId)
            ->where('s.Id', $snapshotId)->first(['v.Id', 'v.ActualUntilDate']);
        $successor = $includeSuccessor
            ? $this->activeVersions($snapshot->CarMakerId)->where('s.SnapshotDate', '>', $date)
                ->orderBy('s.SnapshotDate')->first(['v.Id', 'v.ActualUntilDate', 's.SnapshotDate'])
            : null;

        $obsolete = VarianceRun::query()->where('IsCurrent', true)
            ->whereIn('LatestVersionId', DB::table('dbo.SnapshotVersions')->where('SnapshotId', $snapshotId)->select('Id'));
        if ($active !== null) {
            $obsolete->where('LatestVersionId', '<>', $active->Id);
        }
        $obsolete->update($this->audit->updateAttributes($this->audit->requireContext(), ['IsCurrent' => false, 'Status' => 'STALE']));

        foreach ([$active === null ? null : [$active, $date], $successor === null ? null : [$successor, $successor->SnapshotDate]] as $target) {
            if ($target === null) {
                continue;
            }
            [$version, $targetDate] = $target;
            $previous = $this->activeVersions($snapshot->CarMakerId)->where('s.SnapshotDate', '<', $targetDate)
                ->orderByDesc('s.SnapshotDate')->value('v.Id');
            $current = VarianceRun::query()->where('LatestVersionId', $version->Id)->where('IsCurrent', true)->first();
            if ($current !== null && $current->PreviousVersionId === ($previous === null ? null : (int) $previous)
                && $current->AlgorithmVersion === self::ALGORITHM
                && $current->ActualUntilDate->toDateString() === substr((string) $version->ActualUntilDate, 0, 10)
                && in_array($current->Status, ['PENDING', 'PROCESSING', 'COMPLETED'], true)) {
                continue;
            }
            if ($current !== null) {
                $current->forceFill(['IsCurrent' => false, 'Status' => 'STALE'])->save();
            }
            $run = new VarianceRun;
            $run->forceFill([
                'PreviousVersionId' => $previous, 'LatestVersionId' => $version->Id,
                'ActualUntilDate' => $version->ActualUntilDate, 'AlgorithmVersion' => self::ALGORITHM,
                'Status' => 'PENDING', 'IsCurrent' => true,
            ])->save();
            $queue = Queue::connection(QueuedOperation::CONNECTION);
            if ($queue->getDatabase() !== DB::connection()) {
                throw new LogicException('Variance queue must share the snapshot transaction.');
            }
            $ticket = $queue->push(new CalculateVariance($run->Id, $snapshot->CarMakerId, $actor->Id), queue: QueuedOperation::QUEUE);
            if (! is_numeric($ticket) || (int) $ticket < 1) {
                throw new LogicException('Variance queue ticket was not persisted.');
            }
            $this->audit->record(ActivityEvent::VarianceQueued, $actor, $run->Id, after: [
                'PreviousVersionId' => $run->PreviousVersionId, 'LatestVersionId' => $run->LatestVersionId,
                'AlgorithmVersion' => self::ALGORITHM,
            ]);
        }
    }

    public function isApplicable(VarianceRun $run, int $carmakerId): bool
    {
        $latest = $this->activeVersions($carmakerId)->where('v.Id', $run->LatestVersionId)
            ->first(['s.SnapshotDate', 'v.ActualUntilDate']);
        if ($latest === null || $run->AlgorithmVersion !== self::ALGORITHM
            || substr((string) $latest->ActualUntilDate, 0, 10) !== $run->ActualUntilDate->toDateString()) {
            return false;
        }
        $previous = $this->activeVersions($carmakerId)->where('s.SnapshotDate', '<', $latest->SnapshotDate)
            ->orderByDesc('s.SnapshotDate')->value('v.Id');

        return $run->PreviousVersionId === ($previous === null ? null : (int) $previous);
    }
}
