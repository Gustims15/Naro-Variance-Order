<?php

namespace App\Support\Exports;

use App\Enums\ActivityEvent;
use App\Models\ExportRequest;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class ExportDownload
{
    public function __construct(private readonly ExportWorkflow $workflow, private readonly AuditService $audit) {}

    public function response(User $actor, string $batch, ?string $attempt = null): StreamedResponse
    {
        $handle = null;
        try {
            [$firstId, $path, $size, $downloadName] = DB::transaction(function () use ($actor, $batch, $attempt, &$handle): array {
                $actor = User::query()->lockForUpdate()->findOrFail($actor->Id);
                $rows = $this->workflow->authorizedBatch($actor, $batch);
                $first = ExportRequest::query()->lockForUpdate()->findOrFail($rows->first()->Id);
                abort_if($first->ExpiredAt?->isPast() || $first->Status === 'EXPIRED', 410);
                abort_if($rows->contains(fn ($r) => $r->ExpiredAt?->isPast() || $r->Status === 'EXPIRED'), 410);
                abort_unless($rows->every(fn ($r) => $r->Status === 'COMPLETED'), 409);
                $artifact = $first->SourceReferences['BatchArtifact'] ?? null;
                abort_if($artifact === null, 409);
                $path = ExportFiles::path($artifact['FilePath']);
                abort_unless(is_file($path), 410);
                $handle = fopen($path, 'rb');
                abort_if($handle === false, 410);
                abort_unless(flock($handle, LOCK_EX | LOCK_NB), 409);
                $size = fstat($handle)['size'];
                $this->audit->runWithContext(new AuditContext($actor->User), function () use ($actor, $batch, $first, $attempt): void {
                    $first->forceFill(['SourceReferences' => [...$first->SourceReferences,
                        'DownloadClaimedAt' => now('Asia/Jakarta')->toIso8601String(), 'DownloadAttempt' => $attempt, 'DownloadState' => 'CLAIMED']])->saveOrFail();
                    $this->audit->record(ActivityEvent::ExportDownloadClaimed, $actor, $first->Id, after: ['BatchId' => $batch]);
                });

                return [$first->Id, $path, $size, ExportFiles::downloadName($rows, $path)];
            });
        } catch (Throwable $exception) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            throw $exception;
        }

        return response()->streamDownload(function () use ($handle, $size, $firstId, $actor, $batch, $attempt): void {
            $previousAbortMode = ignore_user_abort(true);
            $sent = false;
            try {
                $sent = fpassthru($handle) === $size && ! connection_aborted();
            } catch (Throwable $exception) {
                GenerateExportBatch::log($exception, $batch);
            } finally {
                fclose($handle);
                try {
                    DB::transaction(function () use ($firstId, $actor, $batch, $sent, $attempt): void {
                        $first = ExportRequest::query()->lockForUpdate()->findOrFail($firstId);
                        if (($first->SourceReferences['DownloadAttempt'] ?? null) !== $attempt) {
                            return;
                        }
                        $this->audit->runWithContext(new AuditContext($actor->User), function () use ($first, $actor, $batch, $sent): void {
                            $first->forceFill(['SourceReferences' => [...$first->SourceReferences,
                                'DownloadState' => $sent ? 'SENT' : 'INTERRUPTED',
                                'DownloadFinishedAt' => now('Asia/Jakarta')->toIso8601String()]])->saveOrFail();
                            $this->audit->record($sent ? ActivityEvent::ExportDownloaded : ActivityEvent::ExportDownloadFailed,
                                $actor, $first->Id, after: ['BatchId' => $batch]);
                        });
                    });
                } catch (Throwable $exception) {
                    GenerateExportBatch::log($exception, $batch);
                } finally {
                    ignore_user_abort($previousAbortMode);
                }
            }
        }, $downloadName, ['Content-Type' => str_ends_with($path, '.zip') ? 'application/zip'
            : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Length' => (string) $size, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
