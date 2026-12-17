<?php

namespace App\Support\Dashboard;

use App\Enums\Permission;
use App\Models\User;
use App\Support\Variance\VarianceScheduling;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Private, disposable dashboard summaries. The database remains the source of truth.
 */
final class DashboardCache
{
    private const string FORMAT = 'dashboard-summary-v3-carmaker';

    private const int TTL = 86400;

    private const int MAX_BYTES = 20 * 1024 * 1024;

    private const int MAX_ENTRIES = 1000;

    public function __construct(private readonly DashboardRead $reader) {}

    /** @return array{0: array, 1: string} */
    public function monthly(User $actor, ?int $carmaker, ?int $model, string $month): array
    {
        return $this->remember($actor, ['monthly', $carmaker, $model, $month],
            fn (): array => $this->reader->monthly($actor, $carmaker, $model, $month));
    }

    /** @return array{0: array, 1: string} */
    public function weekly(User $actor, ?int $carmaker, ?int $model, ?string $start, ?string $end): array
    {
        return $this->remember($actor, ['weekly', $carmaker, $model, $start, $end],
            fn (): array => $this->reader->weekly($carmaker, $model, $start, $end));
    }

    private function remember(User $actor, array $scope, Closure $compute): array
    {
        Gate::forUser($actor)->authorize(Permission::ViewDashboard->value);

        // Never publish uncommitted data or read a committed cache inside transactions.
        if (DB::transactionLevel() !== 0) {
            return [$compute(), 'BYPASS'];
        }

        try {
            $before = $this->sourceRevision();
            $key = hash('sha256', json_encode([
                self::FORMAT, VarianceScheduling::ALGORITHM, (int) $actor->Id, $scope, $before,
            ], JSON_THROW_ON_ERROR));
            $cached = Cache::store('dashboard')->get($key);
            if (is_array($cached) && hash_equals($before, $this->sourceRevision())) {
                return [$cached, 'HIT'];
            }
        } catch (Throwable $exception) {
            report($exception);

            return [$compute(), 'BYPASS'];
        }

        // The original calculation and its existing locks/validation are unchanged.
        $data = $compute();
        try {
            // Do not publish a result computed while an input version was changing.
            if (hash_equals($before, $this->sourceRevision()) && $this->store($key, $data)) {
                return [$data, 'MISS'];
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        return [$data, 'BYPASS'];
    }

    private function sourceRevision(): string
    {
        // Snapshot facts are immutable through the application's import workflow.
        // A revision creates a new version with a NormalizedDataHash.
        // CV mappings are versioned and protected by existing SQL triggers.
        // Include period metadata itself: backfill can modify it in-place.
        // No scanning large order/variance detail tables on cache hits.
        $row = DB::selectOne(<<<'SQL'
            SELECT CONVERT(varchar(64), HASHBYTES('SHA2_256', (
                SELECT
                    DB_NAME() AS DatabaseName,
                    CONVERT(nvarchar(128), SERVERPROPERTY('ServerName')) AS ServerName,
                    JSON_QUERY((SELECT Id, CarMakerName, IsActive, IsDeleted, RegisterDate, UpdateDate
                        FROM dbo.CarMakers ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS CarMakers,
                    JSON_QUERY((SELECT Id, CarMakerId, CarModelName, RegisterDate, UpdateDate
                        FROM dbo.CarModels ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS Models,
                    JSON_QUERY((SELECT Id, CarMakerId, SnapshotDate, RegisterDate, UpdateDate
                        FROM dbo.Snapshots ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS Snapshots,
                    JSON_QUERY((SELECT Id, SnapshotId, CarMakerId, ImportBatchId, VersionNumber,
                        NormalizedDataHash, CvVersionId, ActualUntilDate, IsActive, IsDeleted, RegisterDate, UpdateDate
                        FROM dbo.SnapshotVersions ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS Versions,
                    JSON_QUERY((SELECT b.Id, b.Status, b.IsDeleted, b.RegisterDate, b.UpdateDate
                        FROM dbo.ImportBatches b WHERE EXISTS (
                            SELECT 1 FROM dbo.SnapshotVersions v WHERE v.ImportBatchId = b.Id)
                        ORDER BY b.Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS Batches,
                    JSON_QUERY((SELECT Id, SnapshotVersionId, CarModelId, WorksheetOrder
                        FROM dbo.SnapshotWorksheets ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS Worksheets,
                    JSON_QUERY((SELECT Id, SnapshotWorksheetId, SrNumber, SrIssueDate, EtdPort,
                        SourceColumnNumber, PeriodOrder, TimeChartYear, TimeChartMonth, TimeChartWeek
                        FROM dbo.SnapshotPeriods ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS Periods,
                    JSON_QUERY((SELECT Id, VersionNumber, PreviousVersionId, RegisterDate
                        FROM dbo.CvVersions ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS CvVersions,
                    JSON_QUERY((SELECT Id, SnapshotVersionId, PreviousCvVersionId, NewCvVersionId, RegisterDate
                        FROM dbo.SnapshotCvBindingChanges ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS CvBindings,
                    JSON_QUERY((SELECT Id, LatestVersionId, PreviousVersionId, ActualUntilDate,
                        AlgorithmVersion, Status, IsCurrent, StartedAt, CompletedAt, RegisterDate, UpdateDate
                        FROM dbo.VarianceRuns ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS Runs
                FOR JSON PATH, INCLUDE_NULL_VALUES, WITHOUT_ARRAY_WRAPPER
            )), 2) AS Revision
            SQL, [], false);
        $revision = $row?->Revision;
        if (! is_string($revision) || preg_match('/\A[0-9a-f]{64}\z/i', $revision) !== 1) {
            throw new \RuntimeException('Could not determine dashboard source revision.');
        }

        return strtolower($revision);
    }

    private function store(string $key, array $data): bool
    {
        // Budget includes serialized file payload plus conservative framework overhead.
        $bytes = strlen(serialize($data)) + 1024;
        if ($bytes > self::MAX_BYTES) {
            return false;
        }

        $cache = Cache::store('dashboard');
        // Bound disk usage using a short non-blocking maintenance lock.
        // On contention, return fresh data without storing it.
        return $cache->lock('capacity-maintenance', 30)->get(function () use ($cache, $key, $data, $bytes): bool {
            $directory = config('cache.stores.dashboard.path');
            if (! is_string($directory) || $directory === '') {
                return false;
            }
            if (is_dir($directory)) {
                $files = File::allFiles($directory, false);
                $entries = [];
                $total = 0;
                $expiredBefore = time() - self::TTL;

                foreach ($files as $file) {
                    $path = $file->getPathname();
                    $size = $file->getSize();
                    $mtime = $file->getMTime();
                    if ($mtime <= $expiredBefore && File::delete($path)) {
                        continue;
                    }
                    $entries[] = ['path' => $path, 'size' => $size, 'mtime' => $mtime];
                    $total += $size;
                }
                usort($entries, static fn (array $a, array $b): int => $a['mtime'] <=> $b['mtime']);
                $count = count($entries);
                foreach ($entries as $entry) {
                    if ($total + $bytes <= self::MAX_BYTES && $count < self::MAX_ENTRIES) {
                        break;
                    }
                    if (File::delete($entry['path'])) {
                        $total -= $entry['size'];
                        $count--;
                    }
                }
                if ($total + $bytes > self::MAX_BYTES || $count >= self::MAX_ENTRIES) {
                    return false;
                }
            }

            return $cache->put($key, $data, self::TTL);
        }) === true;
    }
}
