<?php

namespace App\Support\Exports;

use App\Models\ExportRequest;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use DirectoryIterator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class CleanupExports implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = ExportQueue::TIMEOUT;

    public array $backoff = [30, 60];

    public static function schedule(): void
    {
        DB::transaction(function (): void {
            if (ExportQueue::lock('Cleanup.Schedule', 'Transaction')
                && ! DB::table('dbo.jobs')->where('queue', ExportQueue::QUEUE)->where('payload->displayName', self::class)->exists()) {
                ExportQueue::push(new self);
            }
        });
    }

    public function handle(AuditService $audit): void
    {
        try {
            $due = ExportRequest::query()->where('ExpiredAt', '<=', now('UTC'))->where('Status', '<>', 'EXPIRED')
                ->orderBy('Id')->limit(100)->get(['UserId', 'FilterParameters']);
            $seen = [];
            foreach ($due as $request) {
                $batch = $request->FilterParameters['BatchId'] ?? null;
                if ($batch === null || isset($seen[$batch]) || ! ExportQueue::lock('Batch.'.$batch)) {
                    continue;
                }
                $seen[$batch] = true;
                try {
                    $rows = ExportWorkflow::batchQuery($batch, $request->UserId)->get();
                    if (! $rows->contains(fn ($r) => $r->ExpiredAt?->isPast())) {
                        continue;
                    }
                    $audit->runWithContext(new AuditContext('Export cleanup'), function () use ($rows): void {
                        DB::transaction(function () use ($rows): void {
                            foreach ($rows as $row) {
                                $row->forceFill(['Status' => 'EXPIRED'])->saveOrFail();
                            }
                        });
                    });
                    foreach ($rows as $row) {
                        ExportFiles::delete($row->FilePath);
                        ExportFiles::delete($row->SourceReferences['BatchArtifact']['FilePath'] ?? null);
                    }
                } finally {
                    ExportQueue::unlock('Batch.'.$batch);
                }
            }
            $this->orphans();
        } catch (Throwable $exception) {
            GenerateExportBatch::log($exception, 'cleanup');
            throw new RuntimeException('Export cleanup failed.');
        }
    }

    private function orphans(): void
    {
        $directory = storage_path('app/private/exports');
        if (! is_dir($directory)) {
            return;
        }
        $candidates = [];
        $deadline = hrtime(true) + 5_000_000_000;
        foreach (new DirectoryIterator($directory) as $file) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            if (count($candidates) >= 200) {
                $this->removeUnreferenced($candidates);
                $candidates = [];
            }
            if ($file->isDot() || $file->isLink() || $file->getMTime() > time() - 3600) {
                continue;
            }
            $name = $file->getFilename();
            if ($file->isDir() && preg_match('/\A\.(?:weekly|monthly)-cells-[a-f0-9]{32}\z/D', $name)) {
                $this->removeStaleCellCache($file->getPathname(), $deadline);
                continue;
            }
            if (! $file->isFile()) {
                continue;
            }
            if (preg_match('/\A(?:rows-|xlsx-|monthly-)[a-f0-9]{32}\.tmp\z/D', $name)
                || preg_match('/\A(?:monthly-summary-[a-f0-9]{32}\.xlsx\.tmp|monthly-summary-batch-[a-f0-9]{32}\.zip\.tmp)\z/D', $name)
                || preg_match('/\A(?:batch|monthly-batch)-[a-f0-9]{32}\.zip\.tmp\z/D', $name)) {
                unlink($file->getPathname());
            } elseif (preg_match('/\A(?:(?:customer|carmaker)-\d+-[a-f0-9]{32}\.xlsx|monthly-(?:summary-)?[a-f0-9]{32}\.xlsx|batch-[a-f0-9]{32}\.zip|monthly-(?:summary-)?batch-[a-f0-9]{32}\.zip)\z/D', $name)) {
                $candidates[] = 'exports/'.$name;
            }
        }
        $this->removeUnreferenced($candidates);
    }

    private function removeStaleCellCache(string $directory, int $deadline): void
    {
        // Only private, generated cache directories. Never recurse or follow links.
        $paths = [];
        foreach (new DirectoryIterator($directory) as $entry) {
            if ($entry->isDot()) {
                continue;
            }
            if (hrtime(true) >= $deadline || $entry->isLink() || ! $entry->isFile()
                || $entry->getMTime() > time() - 3600) {
                return;
            }
            $paths[] = $entry->getPathname();
        }
        foreach ($paths as $path) {
            if (hrtime(true) >= $deadline) {
                return;
            }
            @unlink($path);
        }
        @rmdir($directory);
    }

    private function removeUnreferenced(array $candidates): void
    {
        if ($candidates === []) {
            return;
        }
        $live = ExportRequest::query()->where('ExpiredAt', '>', now('UTC'))->where('Status', '<>', 'EXPIRED')
            ->where(fn ($q) => $q->whereIn('FilePath', $candidates)->orWhereIn('SourceReferences->BatchArtifact->FilePath', $candidates))
            ->select('FilePath')->selectRaw("JSON_VALUE(SourceReferences, '$.BatchArtifact.FilePath') AS BatchFilePath")->get();
        $protected = [];
        foreach ($live as $row) {
            $protected[$row->FilePath ?? ''] = true;
            $protected[$row->BatchFilePath ?? ''] = true;
        }
        foreach ($candidates as $path) {
            if (! isset($protected[$path])) {
                ExportFiles::delete($path);
            }
        }
    }
}
