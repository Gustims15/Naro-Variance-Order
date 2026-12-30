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
use App\Support\Monthly\MonthlySummaryCv;
use App\Support\Monthly\MonthlySummaryOptions;
use App\Support\Variance\VarianceLock;
use App\Support\Variance\VarianceScheduling;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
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
            $summary = MonthlyReportFilter::isSummary($filter->values);
            $summaryCv = MonthlyReportFilter::summaryUsesCv($filter->values);
            $started = hrtime(true);
            if (! $summary) {
                CvVersionLock::acquire(DB::connection(), true);
            } elseif ($summaryCv) {
                CvVersionLock::acquire(DB::connection(), exclusive: false);
            }
            $candidateQuery = $summary
                ? $this->summaryProductRows($filter->values)
                : $this->monthlyMatchingRows($filter->values);
            $candidateCarMakerIds = $candidateQuery
                ->select('v.CarMakerId')->distinct()->orderBy('v.CarMakerId')
                ->pluck('v.CarMakerId')->map(static fn (mixed $value): int => (int) $value)->unique()->values()->all();
            $candidateMs = (hrtime(true) - $started) / 1e6;
            $validationStarted = hrtime(true);
            foreach ($candidateCarMakerIds as $carmakerId) {
                VarianceLock::acquire($carmakerId, exclusive: ! $summary);
            }

            $actor = User::query()->lockForUpdate()->findOrFail($actor->Id);
            $filter->authorize($actor);
            $summarySnapshots = [];
            if ($summaryCv) {
                // Keep lookup validation and the queued manifest on the same CV bindings.
                foreach ($candidateCarMakerIds as $carmakerId) {
                    $summarySnapshots[$carmakerId] = $this->summarySnapshotVersions($carmakerId, $filter->values);
                }
            }
            $availableRows = $this->monthlyMatchingRows($filter->values, $candidateCarMakerIds)->get();
            $availableCarMakerIds = $availableRows->pluck('CarMakerId')
                ->map(static fn (mixed $value): int => (int) $value)->unique()->values()->all();
            $availableModelIds = $availableRows->pluck('ModelId')
                ->map(static fn (mixed $value): int => (int) $value)->unique()->values()->all();
            $availableFamilies = $availableRows->pluck('Family')->filter(static fn ($value): bool => $value !== null)
                ->unique()->values()->all();
            $available = [
                'customer_ids' => $availableCarMakerIds,
                'model_ids' => $availableModelIds,
                'families' => $availableFamilies,
            ];
            if (! $summary || $summaryCv) {
                $available['cv_ids'] = $availableRows->pluck('CvId')->filter(static fn ($value): bool => $value !== null)
                    ->map(static fn (mixed $value): int => (int) $value)->unique()->values()->all();
            }
            $this->rejectUnavailableSelections($filter->values, $available);
            $matchingRows = ($filter->values['cv_ids'] ?? []) === []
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
            if ($summaryCv && $filter->values['cv_ids'] !== []) {
                $carmakerIds = array_values(array_intersect($carmakerIds, $matchingRows->pluck('CarMakerId')->all()));
            }
            $carmakers = DB::table('dbo.CarMakers')->whereIntegerInRaw('Id', $carmakerIds)
                ->orderBy('Id')->get(['Id', 'CarMakerName']);
            $validationMs = (hrtime(true) - $validationStarted) / 1e6;
            $pinStarted = hrtime(true);
            $year = (int) substr($filter->values['start_period'], 0, 4);
            $month = (int) substr($filter->values['start_period'], 5, 2);
            $sources = [];
            foreach ($carmakers as $carmaker) {
                $snapshots = $summary
                    ? ($summarySnapshots[$carmaker->Id] ?? $this->summarySnapshotVersions((int) $carmaker->Id, $filter->values))
                    : $this->monthlySnapshotVersions((int) $carmaker->Id, $filter->values, $year, $month);
                if ($snapshots->isEmpty()) {
                    continue;
                }
                $sources[] = [$carmaker, $snapshots->map(static fn ($snapshot): array => [
                    'SnapshotVersionId' => (int) $snapshot->SnapshotVersionId,
                    ...($summary && ! $summaryCv ? [] : ['CvVersionId' => $snapshot->CvVersionId === null ? null : (int) $snapshot->CvVersionId]),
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
            if ($summary) {
                Log::info('Monthly Summary manifest timing.', [
                    'batch_id' => $batchId,
                    'candidate_ms' => round($candidateMs, 3),
                    'validation_ms' => round($validationMs, 3),
                    'snapshot_pin_ms' => round((hrtime(true) - $pinStarted) / 1e6, 3),
                    'total_ms' => round((hrtime(true) - $started) / 1e6, 3),
                    'carmaker_count' => count($sources),
                    'snapshot_count' => array_sum(array_map(static fn (array $source): int => count($source[1]), $sources)),
                ]);
            }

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
        $query = MonthlyReportFilter::isSummary($filters)
            ? $this->summaryProductRows($filters, $candidateCarMakerIds)
            : MonthlyReportDataProvider::monthlyOrderRows($filters, $candidateCarMakerIds);

        if (MonthlyReportFilter::isSummary($filters)) {
            if (MonthlyReportFilter::summaryUsesCv($filters)) {
                MonthlySummaryCv::join($query);
                if ($applyCvFilter) {
                    MonthlySummaryCv::filter($query, $filters['cv_ids']);
                }

                return $query->distinct()->select([
                    'v.CarMakerId as CarMakerId', 'worksheet.CarModelId as ModelId', 'p.Family',
                ])->selectRaw(MonthlySummaryCv::ID.' AS CvId');
            }

            return $query->distinct()->select([
                'v.CarMakerId as CarMakerId', 'worksheet.CarModelId as ModelId', 'p.Family',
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

    private function summaryProductRows(array $filters, array $candidateCarMakerIds = []): Builder
    {
        $scope = $filters;
        if (empty($scope['customer_ids']) && $candidateCarMakerIds !== []) {
            $scope['customer_ids'] = $candidateCarMakerIds;
        }
        $query = DB::query()->fromSub(MonthlySummaryOptions::worksheets($scope), 'eligible')
            ->join('dbo.SnapshotWorksheets as worksheet', 'worksheet.Id', '=', 'eligible.WorksheetId')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'eligible.VersionId')
            ->join('dbo.SnapshotProducts as p', 'p.SnapshotWorksheetId', '=', 'eligible.WorksheetId');
        if (! empty($filters['families'])) {
            if (MonthlyReportFilter::summaryUsesCv($filters)) {
                $query->whereRaw('p.Family IN (SELECT [value] FROM OPENJSON(?))', [json_encode($filters['families'], JSON_THROW_ON_ERROR)]);
            } else {
                $query->whereIn('p.Family', $filters['families']);
            }
        }

        return $query;
    }

    private function summarySnapshotVersions(int $carmakerId, array $filters): Collection
    {
        $scope = $filters;
        $scope['customer_ids'] = [$carmakerId];
        $scope['families'] = [];

        $snapshots = DB::query()->fromSub(MonthlySummaryOptions::worksheets($scope), 'eligible')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'eligible.VersionId')
            ->join('dbo.Snapshots as s', 's.Id', '=', 'v.SnapshotId')
            ->whereExists(function (Builder $query): void {
                $query->selectRaw('1')->from('dbo.SnapshotProducts as p')
                    ->whereColumn('p.SnapshotWorksheetId', 'eligible.WorksheetId');
            })
            ->distinct()->orderBy('s.SnapshotDate')->orderBy('v.Id')
            ->get(['v.Id as SnapshotVersionId', 's.SnapshotDate', 'v.ActualUntilDate',
                ...(MonthlyReportFilter::summaryUsesCv($filters) ? ['v.CvVersionId'] : []),
            ]);
        if (MonthlyReportFilter::summaryUsesCv($filters)) {
            $bindings = DB::table('dbo.SnapshotVersions')->whereIntegerInRaw('Id', $snapshots->pluck('SnapshotVersionId')->all())
                ->sharedLock()->pluck('CvVersionId', 'Id');
            foreach ($snapshots as $snapshot) {
                $snapshot->CvVersionId = $bindings[$snapshot->SnapshotVersionId];
            }
        }

        return $snapshots;
    }

    private function monthlySnapshotVersions(
        int $carmakerId,
        array $filters,
        int $year,
        int $month,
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
            ->where('b.Status', 'COMPLETED');
        MonthlyReportDataProvider::applyReportCycle($query);
        $query->where('period.TimeChartYear', $year)->where('period.TimeChartMonth', $month);

        if ($filters['model_ids'] !== []) {
            $query->whereIntegerInRaw('worksheet.CarModelId', $filters['model_ids']);
        }

        return $query->distinct()->orderBy('s.SnapshotDate')->orderBy('v.Id')
            ->get(['v.Id as SnapshotVersionId', 'v.CvVersionId', 's.SnapshotDate', 'v.ActualUntilDate']);
    }

    private function rejectUnavailableSelections(array $filters, array $available): void
    {
        foreach ($available as $field => $choices) {
            if (array_diff($filters[$field], $choices) !== []) {
                throw ValidationException::withMessages([
                    $field => 'Satu atau beberapa pilihan tidak sesuai dengan data TIME CHART aktif completed.',
                ]);
            }
        }
    }
}
