<?php

namespace App\Support\Exports;

use App\Enums\ActivityEvent;
use App\Enums\Permission;
use App\Models\ExportRequest;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use App\Support\Monthly\MonthlyReportFilter;
use App\Support\Variance\VarianceScheduling;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ExportWorkflow
{
    public function __construct(private readonly AuditService $audit, private readonly ExportManifest $manifest) {}

    public function submit(User $actor, array $input): string
    {
        if (($input['report_period'] ?? 'weekly') === 'monthly') {
            return $this->submitMonthly($actor, $input);
        }

        $filter = ExportFilter::fromArray($input);
        $filter->authorize($actor);
        $type = $input['report_type'];
        $key = $input['submission_key'];
        $digest = hash('sha256', json_encode([$filter->values, $type], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $filter, $type, $key, $digest): string {
            if (! ExportQueue::lock('Submit.'.$actor->Id.'.'.$key, 'Transaction')) {
                throw ValidationException::withMessages(['export' => 'Permintaan sedang diproses. Ulangi dengan permintaan yang sama.']);
            }
            $existing = ExportRequest::query()->where('UserId', $actor->Id)
                ->where('FilterParameters->SubmissionKey', $key)->first();
            if ($existing !== null) {
                if (($existing->FilterParameters['SubmissionDigest'] ?? null) !== $digest) {
                    throw ValidationException::withMessages(['export' => 'Kunci permintaan sudah digunakan untuk filter lain.']);
                }

                return $existing->FilterParameters['BatchId'];
            }
            $naming = ExportFiles::namingMetadata($filter->values['customer_ids']);
            $requests = $this->manifest->create($actor, $filter);
            $batch = $requests[0]->SourceReferences['BatchId'];
            $this->audit->runWithContext(new AuditContext($actor->User), function () use ($requests, $key, $digest, $type, $actor, $batch, $filter, $naming): void {
                foreach ($requests as $request) {
                    if (in_array($type, FirstOccurrence::TYPES, true)) {
                        $history ??= FirstOccurrence::history($filter->values['end_date']);
                        $request->forceFill(['SourceReferences' => [...$request->SourceReferences, 'FirstHistory' => $history]]);
                    }
                    $request->forceFill(['FilterParameters' => [...$request->FilterParameters,
                        'SubmissionKey' => $key, 'SubmissionDigest' => $digest, 'ReportType' => $type],
                        'SourceReferences' => [...$request->SourceReferences, 'ExportNaming' => $naming],
                        'ExpiredAt' => now('Asia/Jakarta')->addMinutes(ExportQueue::TEMPORARY_RETENTION_MINUTES),
                    ])->saveOrFail();
                }
                GenerateExportBatch::enqueue($batch, (int) $actor->Id);
                $this->audit->record(ActivityEvent::ExportQueued, $actor, $requests[0]->Id,
                    after: ['BatchId' => $batch, 'ReportType' => $type, 'Status' => 'QUEUED']);
            });

            return $batch;
        }, 3);
    }

    private function submitMonthly(User $actor, array $input): string
    {
        $filter = MonthlyReportFilter::fromArray($input);
        $filter->authorize($actor);
        $key = $input['submission_key'];
        $type = MonthlyReportFilter::isSummary($filter->values) ? 'MONTHLY_SUMMARY' : 'MONTHLY';
        $digest = hash('sha256', json_encode([$filter->values, 'monthly', $type], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $filter, $type, $key, $digest): string {
            if (! ExportQueue::lock('Submit.'.$actor->Id.'.'.$key, 'Transaction')) {
                throw ValidationException::withMessages(['export' => 'Permintaan sedang diproses. Ulangi dengan permintaan yang sama.']);
            }
            $existing = ExportRequest::query()->where('UserId', $actor->Id)
                ->where('FilterParameters->SubmissionKey', $key)->first();
            if ($existing !== null) {
                if (($existing->FilterParameters['SubmissionDigest'] ?? null) !== $digest) {
                    throw ValidationException::withMessages(['export' => 'Kunci permintaan sudah digunakan untuk filter lain.']);
                }

                return $existing->FilterParameters['BatchId'];
            }
            $naming = ExportFiles::namingMetadata($filter->values['customer_ids']);
            $requests = $this->manifest->createMonthly($actor, $filter);
            $batch = $requests[0]->SourceReferences['BatchId'];
            $this->audit->runWithContext(new AuditContext($actor->User), function () use ($requests, $key, $digest, $type, $actor, $batch, $naming): void {
                foreach ($requests as $request) {
                    $request->forceFill(['FilterParameters' => [...$request->FilterParameters,
                        'SubmissionKey' => $key, 'SubmissionDigest' => $digest, 'ReportType' => $type],
                        'SourceReferences' => [...$request->SourceReferences, 'ExportNaming' => $naming],
                        'ExpiredAt' => now('Asia/Jakarta')->addMinutes(ExportQueue::TEMPORARY_RETENTION_MINUTES),
                    ])->saveOrFail();
                }
                GenerateExportBatch::enqueue($batch, (int) $actor->Id);
                $this->audit->record(ActivityEvent::ExportQueued, $actor, $requests[0]->Id,
                    after: ['BatchId' => $batch, 'ReportType' => $type, 'Status' => 'QUEUED']);
            });

            return $batch;
        }, 3);
    }

    public static function batchQuery(string $batch, int $actorId): Builder
    {
        return ExportRequest::query()->where('UserId', $actorId)
            ->where('FilterParameters->BatchId', $batch)->orderBy('Id');
    }

    public function authorizedBatch(User $actor, string $batch): Collection
    {
        Gate::forUser($actor)->authorize(Permission::SelectExportFilters->value);
        $requests = self::batchQuery($batch, (int) $actor->Id)->get();
        abort_if($requests->isEmpty(), 404);
        foreach ($requests as $request) {
            if (($request->FilterParameters['report_period'] ?? 'weekly') === 'monthly') {
                MonthlyReportFilter::fromArray($request->FilterParameters)->authorize($actor);
            } else {
                ExportFilter::fromArray($request->FilterParameters)->authorize($actor);
            }
        }
        if ($requests->count() > 1) {
            Gate::forUser($actor)->authorize(Permission::ExportBulk->value);
        }

        return $requests;
    }

    public function varianceReady(Collection $requests): bool
    {
        $snapshots = $requests->flatMap(fn ($request) => $request->SourceReferences['Snapshots'] ?? []);
        if ($snapshots->isEmpty()) {
            throw new ExportRejected('Export has no pinned variance runs.');
        }
        $runs = DB::table('dbo.VarianceRuns')->whereIntegerInRaw('Id', $snapshots->pluck('VarianceRunId')->unique()->all())
            ->get(['Id', 'LatestVersionId', 'PreviousVersionId', 'ActualUntilDate', 'AlgorithmVersion', 'Status', 'IsCurrent'])->keyBy('Id');
        $ready = true;
        foreach ($snapshots as $snapshot) {
            $run = $runs->get($snapshot['VarianceRunId']);
            if ($run === null || ! $run->IsCurrent
                || $run->AlgorithmVersion !== VarianceScheduling::ALGORITHM
                || $snapshot['AlgorithmVersion'] !== $run->AlgorithmVersion
                || (int) $run->LatestVersionId !== $snapshot['SnapshotVersionId']
                || ($run->PreviousVersionId === null ? null : (int) $run->PreviousVersionId) !== $snapshot['PreviousVersionId']
                || $run->ActualUntilDate !== $snapshot['ActualUntilDate']
                || ! in_array($run->Status, ['PENDING', 'PROCESSING', 'COMPLETED'], true)) {
                throw new ExportRejected('Pinned variance failed or became obsolete.');
            }
            $ready = $ready && $run->Status === 'COMPLETED';
        }

        return $ready;
    }

    public function status(User $actor, string $batch): array
    {
        Gate::forUser($actor)->authorize(Permission::SelectExportFilters->value);
        $requests = self::batchQuery($batch, (int) $actor->Id)
            ->select(['Id', 'Status', 'ExpiredAt', 'ErrorMessage'])
            ->selectRaw("JSON_VALUE(SourceReferences, '$.BatchArtifact.FilePath') AS ArtifactPath")
            ->selectRaw("JSON_VALUE(SourceReferences, '$.WorkbookProgressStage') AS ProgressStage")
            ->selectRaw("JSON_VALUE(SourceReferences, '$.DownloadAttempt') AS DownloadAttempt")
            ->selectRaw("JSON_VALUE(SourceReferences, '$.DownloadState') AS DownloadState")->get();
        abort_if($requests->isEmpty(), 404);
        $first = $requests->first();
        $expired = $requests->contains(fn ($r) => $r->Status === 'EXPIRED' || $r->ExpiredAt?->isPast());
        $failure = $requests->first(fn ($r) => in_array($r->Status, ['FAILED', 'CANCELLED'], true));
        $failed = $failure !== null;
        $ready = ! $expired && ! $failed && $requests->every(fn ($r) => $r->Status === 'COMPLETED')
            && $first->ArtifactPath !== null;
        $working = $requests->contains(fn ($r) => in_array($r->Status, ['PROCESSING', 'COMPLETED'], true));

        $completed = $requests->where('Status', 'COMPLETED')->count();
        $total = $requests->count();
        $active = $requests->first(fn ($r) => $r->Status === 'PROCESSING');
        $stage = $active === null ? 0 : max(0, min(3, (int) $active->ProgressStage));
      
        $progress = $ready ? 100 : intdiv(100 * ($completed * 4 + $stage), $total * 4 + 1);
        $phase = match (true) {
            $expired => 'expired',
            $failed => 'failed',
            $ready => 'ready',
            $completed === $total => 'finalizing',
            $active !== null => match ($stage) {
                1 => 'writing',
                2 => 'saving',
                3 => 'publishing',
                default => 'preparing',
            },
            default => 'queued',
        };

        return ['batch_id' => $batch, 'status' => $expired ? 'EXPIRED' : ($failed ? 'FAILED' : ($ready ? 'COMPLETED' : ($working ? 'PROCESSING' : 'QUEUED'))),
            'completed' => $completed, 'total' => $total,
            'progress_percent' => $progress, 'progress_phase' => $phase,
            'download_url' => $ready ? route('exports.download', ['batch' => $batch]) : null,
            'download_attempt' => $ready ? $first->DownloadAttempt : null,
            'download_state' => $ready ? $first->DownloadState : null,
            'message' => $expired ? 'Masa unduh laporan sudah habis. Silakan export kembali.'
                : ($failed ? ExportFailureNotice::stored($failure->ErrorMessage) : null)];
    }
}
