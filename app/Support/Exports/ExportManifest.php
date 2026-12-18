<?php

namespace App\Support\Exports;

use App\Enums\Permission;
use App\Models\ExportRequest;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use App\Support\Cv\CvVersionLock;
use App\Support\Monthly\MonthlyReportDataProvider;
use App\Support\Monthly\MonthlyReportFilter;
use App\Support\Variance\VarianceLock;
use App\Support\Variance\VarianceScheduling;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ExportManifest
{
    public const string REPORT_TYPE = 'ORDER_DATA';

    public const int VERSION = 2;

    public function __construct(private readonly AuditService $audit, private readonly VarianceScheduling $variance) {}

    /**
     * @return list<ExportRequest>
     */
    public function create(User $actor, ExportFilter $filter): array
    {
        $actor = User::query()->findOrFail($actor->Id);
        $filter->authorize($actor);

        return DB::transaction(function () use ($actor, $filter): array {

            CvVersionLock::acquire(DB::connection(), true);
            $carmakers = DB::table('dbo.CarMakers as c')
                ->whereIn('c.Id', ExportScope::identities($filter->values)->select('v.CarMakerId'));
            $carmakers = $carmakers->orderBy('c.Id')->get(['c.Id', 'c.CarMakerName']);
            foreach ($carmakers as $carmaker) {
                VarianceLock::acquire((int) $carmaker->Id);
            }

            $eligible = ExportScope::identities($filter->values)
                ->whereIntegerInRaw('v.CarMakerId', $carmakers->pluck('Id')->all())->distinct()->pluck('v.CarMakerId');
            $carmakers = $carmakers->whereIn('Id', $eligible)->values();
            $actor = User::query()->lockForUpdate()->findOrFail($actor->Id);
            $filter->authorize($actor);
            $batchId = (string) Str::uuid();
            $versions = DB::table('dbo.SnapshotVersions as v')
                ->join('dbo.Snapshots as s', 's.Id', '=', 'v.SnapshotId')
                ->join('dbo.ImportBatches as b', 'b.Id', '=', 'v.ImportBatchId')
                ->where('v.IsActive', true)->where('v.IsDeleted', false)
                ->where('b.IsDeleted', false)->where('b.Status', 'COMPLETED')
                ->whereRaw('v.CarMakerId IN (SELECT value FROM OPENJSON(?))', [json_encode($carmakers->pluck('Id')->all(), JSON_THROW_ON_ERROR)])
                ->leftJoin('dbo.VarianceRuns as r', function ($join): void {
                    $join->on('r.LatestVersionId', '=', 'v.Id')->where('r.IsCurrent', true);
                })

                ->where('s.SnapshotDate', '<=', $filter->values['end_date'])
                ->orderBy('s.SnapshotDate')->get(['v.CarMakerId', 'v.Id as SnapshotVersionId', 'v.CvVersionId',
                    's.Id as SnapshotId', 's.SnapshotDate', 'v.ActualUntilDate', 'r.Id as VarianceRunId',
                    'r.PreviousVersionId', 'r.Status', 'r.AlgorithmVersion', 'r.ActualUntilDate as RunBoundary'])->groupBy('CarMakerId');
            $sources = [];
            foreach ($carmakers as $carmaker) {
                $snapshots = $versions->get($carmaker->Id, collect());
                if (! $snapshots->contains(static fn ($snapshot): bool => $snapshot->SnapshotDate >= $filter->values['start_date'])) {
                    continue;
                }
                $previousVersion = null;
                foreach ($snapshots as $snapshot) {
                    $previous = $snapshot->PreviousVersionId === null ? null : (int) $snapshot->PreviousVersionId;
                    if (! in_array($snapshot->Status, ['PENDING', 'PROCESSING', 'COMPLETED'], true)
                        || $snapshot->AlgorithmVersion !== VarianceScheduling::ALGORITHM
                        || $snapshot->RunBoundary !== $snapshot->ActualUntilDate || $previous !== $previousVersion) {
                        Gate::forUser($actor)->authorize(Permission::ProcessVariance->value);
                        $this->audit->runWithContext(new AuditContext($actor->User),
                            fn () => $this->variance->changed((int) $snapshot->SnapshotId, $actor, includeSuccessor: false));
                        $run = DB::table('dbo.VarianceRuns')->where('LatestVersionId', $snapshot->SnapshotVersionId)
                            ->where('IsCurrent', true)->first();
                        if ($run === null || $run->AlgorithmVersion !== VarianceScheduling::ALGORITHM) {
                            throw new \LogicException('Variance preparation did not publish a current run.');
                        }
                        $snapshot->VarianceRunId = $run->Id;
                        $snapshot->PreviousVersionId = $run->PreviousVersionId;
                        $snapshot->AlgorithmVersion = $run->AlgorithmVersion;
                    }
                    $previousVersion = (int) $snapshot->SnapshotVersionId;
                }
                $sources[] = [$carmaker, $snapshots->map(static fn ($snapshot): array => [
                    'IsOutput' => $snapshot->SnapshotDate >= $filter->values['start_date'],
                    'SnapshotVersionId' => (int) $snapshot->SnapshotVersionId,
                    'CvVersionId' => $snapshot->CvVersionId === null ? null : (int) $snapshot->CvVersionId,
                    'VarianceRunId' => (int) $snapshot->VarianceRunId,
                    'PreviousVersionId' => $snapshot->PreviousVersionId === null ? null : (int) $snapshot->PreviousVersionId,
                    'SnapshotDate' => $snapshot->SnapshotDate,
                    'ActualUntilDate' => $snapshot->ActualUntilDate,
                    'AlgorithmVersion' => $snapshot->AlgorithmVersion,
                ])->all()];
            }
            if ($sources === []) {
                throw ValidationException::withMessages(['export' => 'Tidak ada data order sesuai filter pada snapshot aktif completed.']);
            }
            if (count($sources) > 1) {
                Gate::forUser($actor)->authorize(Permission::ExportBulk->value);
            }

            return $this->audit->runWithContext(new AuditContext($actor->User), function () use ($sources, $actor, $filter, $batchId): array {
                $requests = [];
                foreach ($sources as [$carmaker, $snapshots]) {
                    $request = new ExportRequest;
                    $request->forceFill([
                        'UserId' => $actor->Id, 'CarMakerId' => $carmaker->Id,
                        'ReportType' => self::REPORT_TYPE, 'Status' => 'QUEUED',
                        'FilterParameters' => [...$filter->values, 'customer_ids' => [(int) $carmaker->Id], 'BatchId' => $batchId],
                        'SourceReferences' => ['ManifestVersion' => self::VERSION, 'BatchId' => $batchId, 'BatchCustomerCount' => count($sources),
                            'CustomerName' => $carmaker->CarMakerName, 'Snapshots' => $snapshots],
                    ])->saveOrFail();
                    $requests[] = $request;
                }

                return $requests;
            });
        }, 3);
    }

    /**
     * @return list<ExportRequest>
     */
    public function createMonthly(User $actor, MonthlyReportFilter $filter): array
    {
        $actor = User::query()->findOrFail($actor->Id);
        $filter->authorize($actor);

        return DB::transaction(function () use ($actor, $filter): array {
            CvVersionLock::acquire(DB::connection(), true);
            $candidateCarMakerIds = $this->monthlyMatchingRows($filter->values)
                ->select('v.CarMakerId')->distinct()->orderBy('v.CarMakerId')
                ->pluck('v.CarMakerId')->map(static fn (mixed $value): int => (int) $value)->unique()->values()->all();
            foreach ($candidateCarMakerIds as $carmakerId) {
                VarianceLock::acquire($carmakerId);
            }

            $actor = User::query()->lockForUpdate()->findOrFail($actor->Id);
            $filter->authorize($actor);
            $availableRows = $this->monthlyMatchingRows($filter->values, $candidateCarMakerIds)->get();
            $availableCarMakerIds = $availableRows->pluck('CarMakerId')
                ->map(static fn (mixed $value): int => (int) $value)->unique()->values()->all();
            $availableModelIds = $availableRows->pluck('ModelId')
                ->map(static fn (mixed $value): int => (int) $value)->unique()->values()->all();
            $availableFamilies = $availableRows->pluck('Family')->filter(static fn ($value): bool => $value !== null)
                ->unique()->values()->all();
            $availableCvIds = $availableRows->pluck('CvId')->filter(static fn ($value): bool => $value !== null)
                ->map(static fn (mixed $value): int => (int) $value)->unique()->values()->all();

            $this->rejectUnavailableSelections($filter->values, [
                'customer_ids' => $availableCarMakerIds,
                'model_ids' => $availableModelIds,
                'families' => $availableFamilies,
                'cv_ids' => $availableCvIds,
            ]);
            $matchingRows = $filter->values['cv_ids'] === []
                ? $availableRows
                : $this->monthlyMatchingRows($filter->values, $candidateCarMakerIds, true)->get();
            if ($matchingRows->isEmpty()) {
                throw ValidationException::withMessages([
                    'export' => 'Tidak ada data order TIME CHART sesuai filter pada snapshot aktif completed.',
                ]);
            }

            $carmakerIds = $filter->values['customer_ids'] !== []
                ? $filter->values['customer_ids']
                : $availableCarMakerIds;
            $carmakers = DB::table('dbo.CarMakers')->whereIntegerInRaw('Id', $carmakerIds)
                ->orderBy('Id')->get(['Id', 'CarMakerName']);
            $summary = isset($filter->values['summary_grouping']);
            $year = (int) substr($filter->values['start_period'], 0, 4);
            $month = (int) substr($filter->values['start_period'], 5, 2);
            $periodStart = sprintf('%04d-%02d-01', $year, $month);
            $periodEnd = CarbonImmutable::createFromFormat('!Y-m', $filter->values['start_period'])
                ->endOfMonth()->format('Y-m-d');
            $sources = [];
            foreach ($carmakers as $carmaker) {
                $snapshots = $summary
                    ? $this->summarySnapshotVersions((int) $carmaker->Id, $filter->values)
                    : $this->monthlySnapshotVersions((int) $carmaker->Id, $filter->values, $year, $month, $periodStart, $periodEnd);
                if ($snapshots->isEmpty()) {
                    continue;
                }
                $sources[] = [$carmaker, $snapshots->map(static fn ($snapshot): array => [
                    'SnapshotVersionId' => (int) $snapshot->SnapshotVersionId,
                    'CvVersionId' => $snapshot->CvVersionId === null ? null : (int) $snapshot->CvVersionId,
                    'SnapshotDate' => $snapshot->SnapshotDate,
                    'ActualUntilDate' => $snapshot->ActualUntilDate,
                ])->all()];
            }
            if ($sources === []) {
                throw ValidationException::withMessages([
                    'export' => 'Tidak ada snapshot aktif completed untuk cakupan TIME CHART terpilih.',
                ]);
            }
            if (count($sources) > 1) {
                Gate::forUser($actor)->authorize(Permission::ExportBulk->value);
            }

            $batchId = (string) Str::uuid();

            return $this->audit->runWithContext(new AuditContext($actor->User), function () use (
                $sources,
                $actor,
                $filter,
                $batchId,
                $year,
                $month,
            ): array {
                $requests = [];
                foreach ($sources as [$carmaker, $snapshots]) {
                    $request = new ExportRequest;
                    $request->forceFill([
                        'UserId' => $actor->Id,
                        'CarMakerId' => $carmaker->Id,
                        'ReportType' => self::REPORT_TYPE,
                        'Status' => 'QUEUED',
                        'FilterParameters' => [
                            ...$filter->values,
                            'customer_ids' => [(int) $carmaker->Id],
                            'report_period' => 'monthly',
                            'time_chart_year' => $year,
                            'time_chart_month' => $month,
                            'BatchId' => $batchId,
                        ],
                        'SourceReferences' => [
                            'ManifestVersion' => self::VERSION,
                            'BatchId' => $batchId,
                            'BatchCustomerCount' => count($sources),
                            'CustomerName' => $carmaker->CarMakerName,
                            'Snapshots' => $snapshots,
                        ],
                    ])->saveOrFail();
                    $requests[] = $request;
                }

                return $requests;
            });
        }, 3);
    }

    private function monthlyMatchingRows(
        array $filters,
        array $candidateCarMakerIds = [],
        bool $applyCvFilter = false,
    ): Builder {
        $query = MonthlyReportDataProvider::monthlyOrderRows($filters, $candidateCarMakerIds);

        if (($filters['summary_grouping'] ?? null) === 'family') {
            return $query->distinct()->select([
                'v.CarMakerId as CarMakerId', 'worksheet.CarModelId as ModelId', 'p.Family',
                DB::raw('NULL as CvId'),
            ]);
        }

        $query->leftJoinSub(
            MonthlyReportDataProvider::strictMappings(
                $candidateCarMakerIds !== [] ? $candidateCarMakerIds : $filters['customer_ids'],
            ),
            'strict_cv',
            function ($join): void {
                $join->on('strict_cv.SnapshotVersionId', '=', 'v.Id')
                    ->on('strict_cv.ProductNo', '=', 'p.ProductNo');
            },
        );
        if ($applyCvFilter && $filters['cv_ids'] !== []) {
            $query->where('strict_cv.CvMappingCount', 1)
                ->whereIntegerInRaw('strict_cv.CvId', $filters['cv_ids']);
        }

        return $query->distinct()->select([
            'v.CarMakerId as CarMakerId',
            'worksheet.CarModelId as ModelId',
            'p.Family',
            DB::raw('CASE WHEN strict_cv.CvMappingCount = 1 THEN strict_cv.CvId ELSE NULL END as CvId'),
        ]);
    }

    private function summarySnapshotVersions(int $carmakerId, array $filters): Collection
    {
        // Pin every relevant snapshot for the selected model/month range, even
        // where one Family or CV disappears in the newest SR Issue Date.
        $scope = $filters;
        $scope['customer_ids'] = [$carmakerId];
        $scope['families'] = [];
        $scope['cv_ids'] = [];

        return MonthlyReportDataProvider::monthlyOrderRows($scope)
            ->distinct()->orderBy('s.SnapshotDate')->orderBy('v.Id')
            ->get(['v.Id as SnapshotVersionId', 'v.CvVersionId', 's.SnapshotDate', 'v.ActualUntilDate']);
    }

    private function monthlySnapshotVersions(
        int $carmakerId,
        array $filters,
        int $year,
        int $month,
        string $periodStart,
        string $periodEnd,
    ): Collection {
        $query = DB::table('dbo.SnapshotPeriods as period')
            ->join('dbo.SnapshotWorksheets as worksheet', 'worksheet.Id', '=', 'period.SnapshotWorksheetId')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'worksheet.SnapshotVersionId')
            ->join('dbo.Snapshots as s', 's.Id', '=', 'v.SnapshotId')
            ->join('dbo.ImportBatches as b', 'b.Id', '=', 'v.ImportBatchId')
            ->where('v.CarMakerId', $carmakerId)
            ->where('v.IsActive', true)
            ->where('v.IsDeleted', false)
            ->where('b.IsDeleted', false)
            ->where('b.Status', 'COMPLETED')
            ->where(function ($query) use ($year, $month, $periodStart, $periodEnd): void {
                $query->where(function ($query) use ($year, $month): void {
                    $query->where('period.TimeChartYear', $year)->where('period.TimeChartMonth', $month);
                })->orWhere(function ($query) use ($periodStart, $periodEnd): void {
                    $query->where(function ($query): void {
                        $query->whereNull('period.TimeChartYear')->orWhereNull('period.TimeChartMonth');
                    })->whereBetween('s.SnapshotDate', [$periodStart, $periodEnd]);
                });
            });

        if ($filters['model_ids'] !== []) {
            $query->whereIntegerInRaw('worksheet.CarModelId', $filters['model_ids']);
        }

        return $query->distinct()->orderBy('s.SnapshotDate')->orderBy('v.Id')
            ->get(['v.Id as SnapshotVersionId', 'v.CvVersionId', 's.SnapshotDate', 'v.ActualUntilDate']);
    }

    private function rejectUnavailableSelections(array $filters, array $available): void
    {
        foreach (['customer_ids', 'model_ids', 'families', 'cv_ids'] as $field) {
            if (array_diff($filters[$field], $available[$field]) !== []) {
                throw ValidationException::withMessages([
                    $field => 'Satu atau beberapa pilihan tidak sesuai dengan data TIME CHART aktif completed.',
                ]);
            }
        }
    }
}
