<?php

namespace App\Support\Exports;

use App\Enums\ActivityEvent;
use App\Models\ExportRequest;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use App\Support\Monthly\MonthlyExcelReportGenerator;
use App\Support\Monthly\MonthlyReportFilter;
use App\Support\Monthly\MonthlySummaryCv;
use App\Support\Monthly\MonthlySummaryExcelReportGenerator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Throwable;

final class GenerateExportBatch implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = ExportQueue::TIMEOUT;

    public array $backoff = [15, 60];

    public readonly string $stepId;

    public function __construct(public readonly string $batchId, public readonly int $actorId)
    {
        $this->stepId = bin2hex(random_bytes(16));
    }

    public static function enqueue(string $batch, int $actorId, int $delay = 0): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Export stage publication requires a transaction.');
        }
        $job = new self($batch, $actorId);
        $first = ExportWorkflow::batchQuery($batch, $actorId)->lockForUpdate()->firstOrFail();
        $first->forceFill(['SourceReferences' => [...$first->SourceReferences,
            'ActiveStep' => $job->stepId, 'ActiveAttempt' => 0]])->saveOrFail();
        ExportQueue::push($job, $delay);
    }

    public function handle(
        ExportWorkflow $workflow,
        ExcelReportGenerator $generator,
        MonthlyExcelReportGenerator $monthlyGenerator,
        AuditService $audit,
    ): void {
        $locked = false;
        $unpublished = null;
        $started = hrtime(true);
        $timing = ['batch_id' => $this->batchId, 'step_id' => $this->stepId,
            'pid' => getmypid(),
            'attempt' => $this->attempts(), 'request_id' => null, 'stage' => 'setup', 'completed' => false];
        try {
            $locked = ExportQueue::lock('Batch.'.$this->batchId);
            if (! $locked) {
                $this->release(30);

                return;
            }
            $actor = User::query()->findOrFail($this->actorId);
            $timing['stage'] = 'setup_authorization';
            $requests = $workflow->authorizedBatch($actor, $this->batchId);
            $first = $requests->first();
            if (isset($first->SourceReferences['BatchArtifact']) || ($first->SourceReferences['ActiveStep'] ?? null) !== $this->stepId) {
                return;
            }
            if ($requests->contains(fn ($r) => $r->ExpiredAt?->isPast()
                || ! in_array($r->Status, ['QUEUED', 'PROCESSING', 'COMPLETED'], true))) {
                throw new ExportRejected('Export batch is no longer processable.');
            }
            if ($requests->count() !== $first->SourceReferences['BatchCustomerCount']) {
                throw new LogicException('Incomplete export batch.');
            }
            $isMonthly = ($first->FilterParameters['report_period'] ?? 'weekly') === 'monthly';
            if (! $isMonthly && ! $workflow->varianceReady($requests)) {
                $timing['stage'] = 'waiting_variance';

                $audit->runWithContext(new AuditContext($actor->User), function (): void {
                    DB::transaction(function (): void {
                        self::enqueue($this->batchId, $this->actorId, 15);
                        $this->delete();
                    }, 3);
                });

                return;
            }
            $target = $requests->first(fn ($r) => $r->Status !== 'COMPLETED');
            $token = bin2hex(random_bytes(16));
            $id = $target?->Id ?? $first->Id;
            $audit->runWithContext(new AuditContext($actor->User), function () use ($id, $token, $target): void {
                DB::transaction(function () use ($id, $token, $target): void {
                    $first = ExportWorkflow::batchQuery($this->batchId, $this->actorId)->lockForUpdate()->firstOrFail();
                    $first->forceFill(['SourceReferences' => [...$first->SourceReferences, 'ActiveAttempt' => $this->attempts()]])->saveOrFail();
                    $row = ExportRequest::query()->lockForUpdate()->findOrFail($id);
                    $row->forceFill(['SourceReferences' => [...$row->SourceReferences, 'WorkToken' => $token, 'WorkbookProgressStage' => 0],
                        'Status' => $target === null ? 'COMPLETED' : 'PROCESSING',
                        'StartedAt' => $row->StartedAt ?? now('Asia/Jakarta'), 'ErrorMessage' => null])->saveOrFail();
                });
            });

            if ($target !== null) {
                $timing['request_id'] = $target->Id;
                $timing['stage'] = 'workbook';
                $progress = function (int $stage) use ($audit, $actor, $id, $token): void {
                    $this->publishProgress($audit, $actor, (int) $id, $token, $stage);
                };
                if (($target->FilterParameters['report_period'] ?? 'weekly') === 'monthly') {
                    $monthlyFilters = $target->FilterParameters;
                    $snapshotVersionIds = array_column(
                        $target->SourceReferences['Snapshots'] ?? [],
                        'SnapshotVersionId',
                    );
                    if ($snapshotVersionIds === []) {
                        throw new ExportRejected('Monthly export has no pinned snapshot versions.');
                    }
                    $monthlyFilters['snapshot_version_ids'] = $snapshotVersionIds;
                    if (MonthlyReportFilter::summaryUsesCv($monthlyFilters)) {
                        $monthlyFilters['snapshot_cv_bindings'] = MonthlySummaryCv::bindings($target->SourceReferences['Snapshots']);
                    }
                    if (($monthlyFilters['ReportType'] ?? 'MONTHLY') === 'MONTHLY_SUMMARY') {
                        $artifact = app(MonthlySummaryExcelReportGenerator::class)->generate(
                            $actor, $monthlyFilters, $progress, MonthlySummaryWorkbookAssembler::sheetTitle($target),
                        );
                    } else {
                        $artifact = $monthlyGenerator->generate($actor, $monthlyFilters, $progress);
                    }
                } else {
                    $artifact = $generator->generate($actor, $target->Id, $target->FilterParameters['ReportType'], $progress);
                }
                $unpublished = $artifact['FilePath'];
            } else {
                $timing['request_id'] = $first->Id;
                $multiple = $requests->count() > 1;
                $mergeSummary = $multiple && ($first->FilterParameters['ReportType'] ?? null) === 'MONTHLY_SUMMARY';
                $timing['stage'] = $mergeSummary ? 'merge_summary_xlsx' : ($multiple ? 'save_zip' : 'reuse_xlsx');
                $assemblyStarted = hrtime(true);
                try {
                    $artifact = match (true) {
                        ! $multiple => ['FilePath' => $first->FilePath, 'FileName' => $first->FileName, 'FileSize' => $first->FileSize],
                        $mergeSummary => MonthlySummaryWorkbookAssembler::merge($requests),
                        default => ExportFiles::zip($requests),
                    };
                } finally {
                    $assemblyMs = round((hrtime(true) - $assemblyStarted) / 1e6, 3);
                    $timing['save_zip_ms'] = $multiple && ! $mergeSummary ? $assemblyMs : 0;
                    if ($mergeSummary) {
                        $timing['merge_summary_xlsx_ms'] = $assemblyMs;
                    }
                }
                $unpublished = $multiple ? $artifact['FilePath'] : null;
            }

            $timing['stage'] = 'publication';
            $publicationStarted = hrtime(true);
            DB::transaction(function () use ($workflow, $audit, $id, $token, $target, $artifact, $started): void {
                $actor = User::query()->lockForUpdate()->findOrFail($this->actorId);
                $requests = $workflow->authorizedBatch($actor, $this->batchId);
                $row = ExportRequest::query()->lockForUpdate()->findOrFail($id);
                if (($row->SourceReferences['WorkToken'] ?? null) !== $token || $row->ExpiredAt?->isPast()
                    || ($requests->first()->SourceReferences['ActiveStep'] ?? null) !== $this->stepId) {
                    throw new ExportRejected('Export publication is obsolete.');
                }
                $audit->runWithContext(new AuditContext($actor->User), function () use ($audit, $actor, $row, $target, $artifact, $requests, $started): void {
                    if ($target !== null) {
                        $row->forceFill(['Status' => 'COMPLETED', 'CompletedAt' => now('Asia/Jakarta'),
                            'ProcessingTimeMs' => (int) ((hrtime(true) - $started) / 1_000_000),
                            'FilePath' => $artifact['FilePath'], 'FileName' => $artifact['FileName'], 'FileSize' => $artifact['FileSize'],
                        ])->saveOrFail();
                        self::enqueue($this->batchId, $this->actorId);
                    } else {
                        $row->forceFill(['SourceReferences' => [...$row->SourceReferences, 'BatchArtifact' => $artifact]])->saveOrFail();
                        $expires = now('Asia/Jakarta')->addMinutes(ExportQueue::DOWNLOAD_RETENTION_MINUTES);
                        foreach ($requests as $request) {
                            ExportRequest::query()->whereKey($request->Id)->update($audit->updateAttributes($audit->requireContext(), ['ExpiredAt' => $expires]));
                        }
                        $audit->record(ActivityEvent::ExportCompleted, $actor, $row->Id,
                            after: ['BatchId' => $this->batchId, 'Status' => 'COMPLETED']);
                    }
                    $this->delete();
                });
            }, 3);
            $unpublished = null;
            $timing['publication_ms'] = round((hrtime(true) - $publicationStarted) / 1_000_000, 3);
            $timing['completed'] = true;
        } catch (Throwable $exception) {
            self::log($exception, $this->batchId, [
                'stage' => $timing['stage'],
                'request_id' => $timing['request_id'],
                'step_id' => $this->stepId,
            ]);
            $failure = ExportFailureNotice::forQueue($exception, $timing['stage']);
            if ($exception instanceof ExportRejected || $exception instanceof AuthorizationException
                || $exception instanceof ValidationException || $exception instanceof LogicException) {
                $this->fail($failure);
            } else {
                throw $failure;
            }
        } finally {
            try {
                ExportFiles::discardUnpublished($unpublished);
            } finally {
                try {
                    if ($locked) {
                        try {
                            ExportQueue::unlock('Batch.'.$this->batchId);
                        } catch (Throwable $exception) {
                            self::log($exception, $this->batchId);
                            throw new RuntimeException('Could not release export lock.');
                        }
                    }
                } finally {
                    Log::info('Export job timing.', [...$timing,
                        'total_ms' => round((hrtime(true) - $started) / 1_000_000, 3)]);
                }
            }
        }
    }

    private function publishProgress(AuditService $audit, User $actor, int $id, string $token, int $stage): void
    {
        if ($stage < 1 || $stage > 3) {
            return;
        }

        try {
            $audit->runWithContext(new AuditContext($actor->User), function () use ($id, $token, $stage): void {
                DB::transaction(function () use ($id, $token, $stage): void {
                    $row = ExportRequest::query()->lockForUpdate()->find($id);
                    if ($row === null || $row->Status !== 'PROCESSING' || $row->ExpiredAt?->isPast()
                        || ($row->SourceReferences['WorkToken'] ?? null) !== $token
                        || (int) ($row->SourceReferences['WorkbookProgressStage'] ?? 0) >= $stage) {
                        return;
                    }

                    $row->forceFill(['SourceReferences' => [...$row->SourceReferences,
                        'WorkbookProgressStage' => $stage]])->saveOrFail();
                });
            });
        } catch (Throwable $exception) {
            Log::warning('Export progress update failed.', [
                'batch_id' => $this->batchId, 'request_id' => $id, 'stage' => $stage,
                'type' => $exception::class,
            ]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $locked = false;
        try {
            $locked = ExportQueue::lock('Batch.'.$this->batchId);
            if (! $locked) {
                throw new RuntimeException('Could not record export failure.');
            }
            $audit = app(AuditService::class);
            $message = ExportFailureNotice::message($exception);
            DB::transaction(function () use ($audit, $message): void {
                $rows = ExportWorkflow::batchQuery($this->batchId, $this->actorId)->lockForUpdate()->get();
                $first = $rows->first();
                if ($first === null || isset($first->SourceReferences['BatchArtifact']) || $first->Status === 'EXPIRED'
                    || ($first->SourceReferences['ActiveStep'] ?? null) !== $this->stepId
                    || ($first->SourceReferences['ActiveAttempt'] ?? 0) > $this->attempts()) {
                    return;
                }
                $audit->runWithContext(new AuditContext($first->RegisterUser), function () use ($audit, $rows, $first, $message): void {
                    foreach ($rows as $row) {
                        if ($row->Status !== 'COMPLETED' || $row->Id === $first->Id) {
                            $row->forceFill(['Status' => 'FAILED', 'CompletedAt' => now('Asia/Jakarta'),
                                'ErrorMessage' => $message])->saveOrFail();
                        }
                    }
                    $audit->record(ActivityEvent::ExportFailed, User::query()->find($this->actorId), $first->Id,
                        after: ['BatchId' => $this->batchId, 'Status' => 'FAILED']);
                });
            });
        } catch (Throwable $failure) {
            self::log($failure, $this->batchId);
            throw new RuntimeException('Could not record export failure.');
        } finally {
            try {
                if ($locked) {
                    ExportQueue::unlock('Batch.'.$this->batchId);
                }
            } catch (Throwable $failure) {
                self::log($failure, $this->batchId);
                throw new RuntimeException('Could not release export failure lock.');
            }
        }
    }

    public static function log(Throwable $exception, string $batch, array $context = []): void
    {
        $root = $exception;
        for ($depth = 0; $depth < 16 && $root->getPrevious() !== null; $depth++) {
            $root = $root->getPrevious();
        }
        $details = [
            ...$context,
            'batch' => $batch,
            'type' => $root::class,
            'message' => $root->getMessage(),
            'file' => basename($root->getFile()),
            'line' => $root->getLine(),
        ];
        if ($exception instanceof ValidationException) {
            $details['validation_errors'] = $exception->errors();
        }

        Log::error('Export operation failed.', $details);
    }
}
