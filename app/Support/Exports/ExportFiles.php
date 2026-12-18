<?php

namespace App\Support\Exports;

use App\Models\ExportRequest;
use Illuminate\Support\Collection;
use RuntimeException;
use Throwable;
use ZipArchive;

final class ExportFiles
{
    public static function discardUnpublished(?string $relative): void
    {
        if ($relative === null) {
            return;
        }
        try {

            if (! ExportRequest::query()->where('FilePath', $relative)
                ->orWhere('SourceReferences->BatchArtifact->FilePath', $relative)->exists()) {
                self::delete($relative);
            }
        } catch (Throwable $exception) {

            GenerateExportBatch::log($exception, 'artifact-reconciliation');
        }
    }

    public static function path(string $relative): string
    {
        if (preg_match('~\Aexports/(?:(?:customer|carmaker)-\d+-[a-f0-9]{32}\.xlsx|monthly-(?:summary-)?[a-f0-9]{32}\.xlsx|batch-[a-f0-9]{32}\.zip|monthly-(?:summary-)?batch-[a-f0-9]{32}\.zip)\z~D', $relative) !== 1) {
            throw new RuntimeException('Invalid export artifact path.');
        }

        return storage_path('app/private/'.$relative);
    }

    public static function delete(?string $relative): void
    {
        if ($relative === null) {
            return;
        }
        $path = self::path($relative);
        if (! is_file($path)) {
            return;
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return;
        }
        try {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                // Close first for Windows; expiry has already prevented new authorized downloads.
                fclose($handle);
                $handle = null;
                if (is_file($path) && ! unlink($path)) {
                    throw new RuntimeException('Could not remove expired export artifact.');
                }
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    public static function zip(Collection $requests): array
    {
        $isMonthly = ($requests->first()?->FilterParameters['report_period'] ?? 'weekly') === 'monthly';
        $isSummary = ($requests->first()?->FilterParameters['ReportType'] ?? null) === 'MONTHLY_SUMMARY';
        $prefix = $isSummary ? 'monthly-summary-batch-' : ($isMonthly ? 'monthly-batch-' : 'batch-');
        $relative = 'exports/'.$prefix.bin2hex(random_bytes(16)).'.zip';
        $final = self::path($relative);
        $temporary = $final.'.tmp';
        $zip = new ZipArchive;
        $opened = false;
        try {
            if ($zip->open($temporary, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('Could not create export archive.');
            }
            $opened = true;
            foreach ($requests as $request) {
                $entry = ($isSummary ? 'Monthly-Summary-CarMaker-' : ($isMonthly ? 'Monthly-CarMaker-' : 'CarMaker-')).$request->CarMakerId.'.xlsx';
                if (! $zip->addFile(self::path($request->FilePath), $entry)) {
                    throw new RuntimeException('Could not add carmaker workbook.');
                }
                $zip->setCompressionName($entry, ZipArchive::CM_STORE);
            }
            if (! $zip->close()) {
                throw new RuntimeException('Could not close export archive.');
            }
            $opened = false;
            $size = filesize($temporary);
            if ($size === false || $size < 1 || ! rename($temporary, $final)) {
                throw new RuntimeException('Could not publish export archive.');
            }

            return ['FilePath' => $relative, 'FileName' => basename($relative), 'FileSize' => $size];
        } finally {
            if ($opened) {
                $zip->close();
            }
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
