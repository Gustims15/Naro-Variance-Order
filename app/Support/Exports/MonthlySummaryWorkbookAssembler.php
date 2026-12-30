<?php

namespace App\Support\Exports;

use App\Models\ExportRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use RuntimeException;

final class MonthlySummaryWorkbookAssembler
{
    private const int MEMORY_RESERVE = 96 * 1024 * 1024;

    private const int ESTIMATED_BYTES_PER_CELL = 4096;

    public static function sheetTitle(ExportRequest $request, array $existing = []): string
    {
        $name = (string) ($request->SourceReferences['CustomerName'] ?? '');
        $name = str_replace(['[', ']', ':', '*', '?', '/', chr(92)], '_', $name);
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/u', '_', $name);
        $name = trim($name, " '\t\r\n");
        if ($name === '') {
            $name = 'CarMaker '.$request->CarMakerId;
        }
        if (mb_strtolower($name, 'UTF-8') === 'history') {
            $name .= '_';
        }
        $used = array_map(static fn (string $title): string => mb_strtolower($title, 'UTF-8'), $existing);
        $base = $name;
        $title = rtrim(mb_substr($base, 0, 31, 'UTF-8'), " '");
        for ($i = 2; in_array(mb_strtolower($title, 'UTF-8'), $used, true); $i++) {
            $suffix = ' ('.$i.')';
            $title = rtrim(mb_substr($base, 0, 31 - strlen($suffix), 'UTF-8'), " '").$suffix;
        }

        return $title;
    }

    public static function merge(Collection $requests): array
    {
        if ($requests->count() < 2) {
            throw new RuntimeException('Monthly Summary merge requires multiple workbooks.');
        }

        $started = hrtime(true);
        $relative = 'exports/monthly-summary-'.bin2hex(random_bytes(16)).'.xlsx';
        $final = ExportFiles::path($relative);
        $temporary = $final.'.tmp';
        $book = null;
        $source = null;
        $writer = null;

        try {
            foreach ($requests as $request) {
                if (($request->FilterParameters['ReportType'] ?? null) !== 'MONTHLY_SUMMARY'
                    || $request->Status !== 'COMPLETED' || ! is_string($request->FilePath)
                    || ! preg_match('~\Aexports/monthly-summary-[a-f0-9]{32}\.xlsx\z~D', $request->FilePath)) {
                    throw new RuntimeException('Invalid Monthly Summary source workbook.');
                }
                $path = ExportFiles::path($request->FilePath);
                $handle = is_file($path) ? fopen($path, 'rb') : false;
                if ($handle === false) {
                    throw new ExportRejected('Monthly Summary source snapshot workbook is no longer available.');
                }

                try {
                    if (! flock($handle, LOCK_SH | LOCK_NB)) {
                        throw new RuntimeException('Could not read Monthly Summary source workbook.');
                    }
                    self::memoryGuard();
                    $reader = new XlsxReader;
                    $reader->setReadDataOnly(false);
                    $info = $reader->listWorksheetInfo($path);
                    if (count($info) !== 1) {
                        throw new RuntimeException('Monthly Summary source must contain exactly one worksheet.');
                    }
                    $cells = (int) $info[0]['totalRows'] * (int) $info[0]['totalColumns'];
                    self::memoryGuard($cells * self::ESTIMATED_BYTES_PER_CELL);
                    $source = $reader->load($path);
                    unset($reader, $info);
                    if ($source->getSheetCount() !== 1) {
                        throw new RuntimeException('Monthly Summary source must contain exactly one worksheet.');
                    }
                    self::memoryGuard();
                    $sheet = $source->getSheet(0);
                    $sheet->setTitle(self::sheetTitle($request, $book?->getSheetNames() ?? []));

                    if ($book === null) {
                        $book = $source;
                        $source = null;
                    } else {
                        $book->addExternalSheet($sheet);
                        $source->disconnectWorksheets();
                        $source = null;
                    }
                    unset($sheet);
                    gc_collect_cycles();
                    self::memoryGuard();
                } finally {
                    fclose($handle);
                }
            }

            if (! $book instanceof Spreadsheet || $book->getSheetCount() !== $requests->count()) {
                throw new RuntimeException('Monthly Summary workbook is incomplete.');
            }
            $book->setActiveSheetIndex(0);
            $book->getProperties()->setCreator('NORA-PPC')->setTitle('Monthly Summary Report');
            self::memoryGuard();
            $writer = new XlsxWriter($book);
            $writer->setPreCalculateFormulas(false);
            $writer->setUseDiskCaching(true, dirname($final));
            $writer->save($temporary);
            unset($writer);

            $size = filesize($temporary);
            if ($size === false || $size < 1 || ! rename($temporary, $final)) {
                throw new RuntimeException('Could not publish Monthly Summary workbook.');
            }

            Log::info('Monthly Summary merge timing.', [
                'sheet_count' => $book->getSheetCount(),
                'file_size' => $size,
                'total_ms' => round((hrtime(true) - $started) / 1e6, 3),
                'peak_allocated_bytes' => memory_get_peak_usage(true),
            ]);

            return ['FilePath' => $relative, 'FileName' => basename($relative), 'FileSize' => $size];
        } finally {
            unset($writer);
            $source?->disconnectWorksheets();
            $book?->disconnectWorksheets();
            unset($source, $book);
            gc_collect_cycles();
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private static function memoryGuard(int $estimatedAdditionalBytes = 0): void
    {
        $configured = ini_parse_quantity((string) ini_get('memory_limit'));
        $workerLimit = ExportQueue::MEMORY * 1024 * 1024;
        $limit = $configured > 0 ? min($configured, $workerLimit) : $workerLimit;
        if (memory_get_usage(true) + $estimatedAdditionalBytes + self::MEMORY_RESERVE > $limit) {
            throw new ExportRejected('Monthly Summary gabungan terlalu besar untuk kapasitas memori. Persempit periode atau Family.');
        }
    }
}
