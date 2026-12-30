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

final class DashboardCache
{
    private const string FORMAT = 'dashboard-v9-scoped-periods';

    private const int TTL = 86400;

    private const int MAX_BYTES = 20 * 1024 * 1024;

    private const int MAX_ENTRIES = 1000;

    public function __construct(private readonly DashboardRead $reader) {}

    public function monthly(User $actor, int $carmaker, int $model, string $month): array
    {
        return $this->remember($actor, ['monthly-wow-compact-v4-period-variance', $carmaker, $model, $month],
            fn (): array => $this->reader->monthly($actor, $carmaker, $model, $month));
    }

    public function weekly(User $actor, int $carmaker, int $model, string $start, string $end, bool $compact = false): array
    {
        return $this->remember($actor, ['weekly-v9-batch', $carmaker, $model, $start, $end, $compact],
            fn (): array => $this->reader->weekly($carmaker, $model, $start, $end, $compact));
    }

    public function periods(User $actor, int $carmaker, int $model): array
    {
        return $this->remember($actor, ['periods', $carmaker, $model], fn (): array => [
            'periods' => $this->reader->periods($carmaker, $model),
            'months' => $this->reader->months($carmaker, $model),
        ]);
    }

    private function remember(User $actor, array $scope, Closure $compute): array
    {
        Gate::forUser($actor)->authorize(Permission::ViewDashboard->value);

        if (DB::transactionLevel() !== 0) {
            return [$compute(), 'BYPASS'];
        }

        try {
            $before = $this->sourceRevision($scope[1], $scope[2]);
            $key = hash('sha256', json_encode([
                self::FORMAT, VarianceScheduling::ALGORITHM, $scope, $before,
            ], JSON_THROW_ON_ERROR));
            $cached = Cache::store('dashboard')->get($key);
            if (is_array($cached) && hash_equals($before, $this->sourceRevision($scope[1], $scope[2]))) {
                return [$cached, 'HIT'];
            }
        } catch (Throwable $exception) {
            report($exception);

            return [$compute(), 'BYPASS'];
        }

        $data = $compute();
        try {
            if (hash_equals($before, $this->sourceRevision($scope[1], $scope[2])) && $this->store($key, $data)) {
                return [$data, 'MISS'];
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        return [$data, 'BYPASS'];
    }

    private function sourceRevision(int $maker, int $lane): string
    {
        $row = DB::selectOne(<<<'SQL'
            DECLARE @maker int = ?, @lane int = ?;
            SELECT CONVERT(varchar(64), HASHBYTES('SHA2_256', (
                SELECT
                    DB_NAME() AS DatabaseName,
                    CONVERT(nvarchar(128), SERVERPROPERTY('ServerName')) AS ServerName,
                    JSON_QUERY((SELECT Id, CarMakerName, IsActive, IsDeleted, RegisterDate, UpdateDate
                        FROM dbo.CarMakers WHERE Id = @maker ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS CarMakers,
                    JSON_QUERY((SELECT Id, CarMakerId, CarModelName, RegisterDate, UpdateDate
                        FROM dbo.CarModels WHERE Id = @lane ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS Models,
                    JSON_QUERY((SELECT Id, CarMakerId, SnapshotDate, RegisterDate, UpdateDate
                        FROM dbo.Snapshots WHERE CarMakerId = @maker ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS Snapshots,
                    JSON_QUERY((SELECT Id, SnapshotId, CarMakerId, ImportBatchId, VersionNumber,
                        NormalizedDataHash, CvVersionId, ActualUntilDate, IsActive, IsDeleted, RegisterDate, UpdateDate
                        FROM dbo.SnapshotVersions WHERE CarMakerId = @maker ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS Versions,
                    JSON_QUERY((SELECT b.Id, b.Status, b.IsDeleted, b.RegisterDate, b.UpdateDate
                        FROM dbo.ImportBatches b WHERE EXISTS (
                            SELECT 1 FROM dbo.SnapshotVersions v WHERE v.ImportBatchId = b.Id AND v.CarMakerId = @maker)
                        ORDER BY b.Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS Batches,
                    JSON_QUERY((SELECT Id, SnapshotVersionId, CarModelId, WorksheetOrder
                        FROM dbo.SnapshotWorksheets WHERE CarModelId = @lane ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS Worksheets,
                    JSON_QUERY((SELECT Id, SnapshotWorksheetId, SrNumber, SrIssueDate, EtdPort,
                        SourceColumnNumber, PeriodOrder, TimeChartYear, TimeChartMonth, TimeChartWeek
                        FROM dbo.SnapshotPeriods WHERE SnapshotWorksheetId IN (SELECT Id FROM dbo.SnapshotWorksheets WHERE CarModelId = @lane) ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS Periods,
                    JSON_QUERY((SELECT Id, VersionNumber, PreviousVersionId, RegisterDate
                        FROM dbo.CvVersions ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS CvVersions,
                    JSON_QUERY((SELECT Id, SnapshotVersionId, PreviousCvVersionId, NewCvVersionId, RegisterDate
                        FROM dbo.SnapshotCvBindingChanges WHERE SnapshotVersionId IN (SELECT Id FROM dbo.SnapshotVersions WHERE CarMakerId = @maker) ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS CvBindings,
                    JSON_QUERY((SELECT Id, LatestVersionId, PreviousVersionId, ActualUntilDate,
                        AlgorithmVersion, Status, IsCurrent, StartedAt, CompletedAt, RegisterDate, UpdateDate
                        FROM dbo.VarianceRuns WHERE LatestVersionId IN (SELECT Id FROM dbo.SnapshotVersions WHERE CarMakerId = @maker) ORDER BY Id FOR JSON PATH, INCLUDE_NULL_VALUES)) AS Runs
                FOR JSON PATH, INCLUDE_NULL_VALUES, WITHOUT_ARRAY_WRAPPER
            )), 2) AS Revision
            SQL, [$maker, $lane], false);
        $revision = $row?->Revision;
        if (! is_string($revision) || preg_match('/\A[0-9a-f]{64}\z/i', $revision) !== 1) {
            throw new \RuntimeException('Could not determine dashboard source revision.');
        }

        return strtolower($revision);
    }

    private function store(string $key, array $data): bool
    {
        $bytes = strlen(serialize($data)) + 1024;
        if ($bytes > self::MAX_BYTES) {
            return false;
        }

        $cache = Cache::store('dashboard');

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
