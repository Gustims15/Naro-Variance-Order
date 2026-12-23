<?php

namespace App\Support\Exports;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;
use Throwable;

final class ExportFailureNotice
{
    private const PREFIX = 'NORA_EXPORT_FAILURE:';

    private const MESSAGES = [
        'no_data' => 'Tidak ada data sesuai filter. Periksa CarMaker, CarLane, periode dan filter laporan.',
        'capacity' => 'Laporan melebihi kapasitas Excel atau memori. Persempit periode atau filter laporan.',
        'source' => 'Data sumber atau mapping CV berubah atau tidak tersedia. Periksa data import dan export ulang.',
        'variance' => 'Hasil variance belum tersedia atau sudah tidak berlaku. Periksa status perhitungan variance dan export ulang.',
        'authorization' => 'Hak akses export tidak tersedia. Login kembali atau hubungi admin.',
        'validation' => 'Pilihan filter tidak valid. Periksa kembali filter laporan.',
        'database' => 'Terjadi gangguan saat mengakses database. Coba kembali atau hubungi admin jika berulang.',
        'timeout' => 'Waktu pemrosesan export terlampaui. Persempit filter dan coba kembali.',
        'attempts' => 'Percobaan pemrosesan export habis. Coba kembali atau hubungi admin jika berulang.',
        'file' => 'File laporan gagal disiapkan. Coba kembali atau minta admin memeriksa penyimpanan server.',
        'obsolete' => 'Permintaan export tidak lagi berlaku. Buat permintaan export baru.',
        'unknown' => 'Terjadi kesalahan saat memproses export. Coba kembali atau hubungi admin jika berulang.',
    ];

    public static function code(?Throwable $exception, string $stage = ''): string
    {
        if ($exception === null) {
            return 'unknown';
        }
        $message = $exception->getMessage();
        if (str_starts_with($message, self::PREFIX)) {
            $code = substr($message, strlen(self::PREFIX));
            return isset(self::MESSAGES[$code]) ? $code : 'unknown';
        }

        return match (true) {
            $exception instanceof TimeoutExceededException => 'timeout',
            $exception instanceof MaxAttemptsExceededException => 'attempts',
            $exception instanceof AuthorizationException => 'authorization',
            $exception instanceof ValidationException => 'validation',
            $exception instanceof ModelNotFoundException => 'source',
            $exception instanceof PDOException => 'database',
            $exception instanceof ExportRejected => match (true) {
                preg_match('/no (?:monthly report (?:detail|data)|export data) matches|tidak ada data monthly summary/i', $message) === 1 => 'no_data',
                preg_match('/capacity|memory reserve|terlalu besar/i', $message) === 1 => 'capacity',
                str_contains($message, 'variance') => 'variance',
                preg_match('/no longer processable|publication is obsolete/i', $message) === 1 => 'obsolete',
                preg_match('/snapshot|mapping cv|cv bindings/i', $message) === 1 => 'source',
                default => 'unknown',
            },
            $stage === 'save_zip',
            preg_match('/^(?:Could not (?:create (?:private |temporary |export )|(?:write|read|rewind) export spool|(?:publish|finalize) .*workbook|finalize workbook)|(?:Monthly (?:Report|Summary) )?workbook was not written)/i', $message) === 1,
            $exception instanceof \PhpOffice\PhpSpreadsheet\Writer\Exception => 'file',
            default => 'unknown',
        };
    }

    // Preserve the reason across queue retries without exposing a raw exception.
    public static function forQueue(Throwable $exception, string $stage): RuntimeException
    {
        return new RuntimeException(self::PREFIX.self::code($exception, $stage));
    }

    public static function message(?Throwable $exception): string
    {
        return self::MESSAGES[self::code($exception)];
    }

    public static function stored(?string $value): string
    {
        return in_array($value, self::MESSAGES, true) ? $value : self::MESSAGES['unknown'];
    }
}
