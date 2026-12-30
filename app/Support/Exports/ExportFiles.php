<?php

namespace App\Support\Exports;

use App\Models\ExportRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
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

    public static function namingMetadata(array $customerIds): array
    {
        return [
            'Scope' => match (count($customerIds)) {
                0 => 'ALL_CARMAKER',
                1 => 'SINGLE',
                default => 'MULTI_CARMAKER',
            },
            'Date' => now('Asia/Jakarta')->format('Ymd'),
        ];
    }

    public static function downloadName(Collection $requests, string $path): string
    {
        $first = $requests->first();
        $scope = $first->SourceReferences['ExportNaming']['Scope'] ?? null;
        $customer = match ($scope) {
            'ALL_CARMAKER', 'MULTI_CARMAKER' => $scope,
            default => $requests->count() > 1 ? 'MULTI_CARMAKER' : self::customerName($first),
        };
        $extension = str_ends_with($path, '.zip') ? '.zip' : '.xlsx';

        return self::reportName($first).'_'.$customer.'_'.self::exportDate($first).$extension;
    }

    private static function reportName(ExportRequest $request): string
    {
        $filters = $request->FilterParameters;

        return match ($filters['ReportType'] ?? null) {
            'MONTHLY_SUMMARY' => 'Monthly_Summary',
            'MONTHLY' => 'Monthly_Report',
            'NEW_PRODUCT' => 'New_Product',
            'NEW_ORDER' => 'New_Order',
            default => ($filters['report_period'] ?? 'weekly') === 'monthly'
                ? 'Monthly_Report'
                : 'Weekly_Report',
        };
    }

    private static function customerName(ExportRequest $request): string
    {
        $name = strtoupper(Str::ascii((string) ($request->SourceReferences['CustomerName'] ?? '')));
        $name = trim((string) preg_replace('/[^A-Z0-9]+/', '_', $name), '_');
        $name = rtrim(substr($name, 0, 80), '_');

        return $name === '' ? 'CARMAKER_'.$request->CarMakerId : $name;
    }

    private static function exportDate(ExportRequest $request): string
    {
        $date = $request->SourceReferences['ExportNaming']['Date'] ?? null;
        if (is_string($date) && preg_match('/^\d{8}$/D', $date) === 1) {
            return $date;
        }

        return ($request->CompletedAt ?? now('Asia/Jakarta'))->setTimezone('Asia/Jakarta')->format('Ymd');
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
            $date = self::exportDate($requests->first());
            $used = [];
            foreach ($requests as $request) {
                $stem = self::reportName($request).'_'.self::customerName($request).'_'.$date;
                $entry = $stem.'.xlsx';
                $suffix = 2;
                while (isset($used[$entry])) {
                    $entry = $stem.'_'.($suffix++).'.xlsx';
                }
                $used[$entry] = true;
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
