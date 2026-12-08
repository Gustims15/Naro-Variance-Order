<?php

namespace App\Support\Cv;

use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

final class CvIdentifier
{
    public const string FORMULA_EMPTY = 'Hasil rumus kosong atau belum tersimpan. Pastikan rumus menghasilkan identifier, hitung ulang di Excel, lalu simpan dan unggah kembali.';

    public const string FORMULA_ERROR = 'Hasil rumus berisi kesalahan Excel. Perbaiki rumus, hitung ulang, lalu simpan dan unggah kembali.';

    public const string FORMULA_AMBIGUOUS = 'Jenis hasil rumus tidak dapat digunakan. Pastikan hasilnya berupa teks atau angka bulat, lalu hitung ulang dan simpan file.';

    public static function productNo(string $value): string
    {
        return self::normalize($value, 100);
    }

    public static function cvCode(string $value): string
    {
        return self::normalize($value, 50);
    }

    public static function excelText(Cell $cell): string
    {
        $value = $cell->getValue();
        if ($value instanceof RichText) {
            $value = $value->getPlainText();
        }
        if (! is_string($value) || ! in_array($cell->getDataType(), [
            DataType::TYPE_STRING,
            DataType::TYPE_STRING2,
            DataType::TYPE_INLINE,
        ], true)) {
            throw new InvalidArgumentException('Isi sel dengan teks.');
        }

        return $value;
    }

    public static function excelIdentifier(Cell $cell, int|float|string|null $formulaResult = null): string
    {
        if (is_string($formulaResult)) {
            return $formulaResult;
        }
        if ($formulaResult === null && $cell->getDataType() !== DataType::TYPE_NUMERIC) {
            return match ($cell->getDataType()) {
                DataType::TYPE_FORMULA => throw new InvalidArgumentException(self::FORMULA_EMPTY),
                DataType::TYPE_BOOL => throw new InvalidArgumentException('Nilai TRUE atau FALSE tidak dapat diimpor. Masukkan Product No atau CV yang benar.'),
                DataType::TYPE_ERROR => throw new InvalidArgumentException('Sel Excel berisi kesalahan. Ganti dengan Product No atau CV yang benar.'),
                default => self::excelText($cell),
            };
        }

        $value = $formulaResult ?? $cell->getValue();
        $format = $cell->getWorksheet()->getParentOrThrow()->getCellXfByIndex($cell->getXfIndex())->getNumberFormat()->getFormatCode() ?? '';
        $padding = 0;
        if (strcasecmp($format, NumberFormat::FORMAT_GENERAL) !== 0) {
            if (preg_match('/\A0+\z/', $format) === 1) {
                $padding = strlen($format);
            } elseif (Date::isDateTimeFormatCode($format)) {
                throw new InvalidArgumentException('Tanggal atau waktu tidak dapat diimpor. Masukkan identifier asli sebagai teks.');
            } else {
                throw new InvalidArgumentException('Format angka ambigu. Gunakan format General, pola nol seperti 00000, atau masukkan identifier asli sebagai teks.');
            }
        }
        if ((! is_int($value) && ! is_float($value)) || ! is_finite($value) || abs($value) > 999999999999999) {
            throw new InvalidArgumentException(self::precisionMessage());
        }
        if (floor($value) !== (float) $value) {
            throw new InvalidArgumentException('Angka pecahan tidak dapat diimpor. Jika titik atau koma bagian dari identifier, masukkan identifier asli sebagai teks.');
        }

        $digits = str_pad((string) (int) abs($value), $padding, '0', STR_PAD_LEFT);

        return $value < 0 ? '-'.$digits : $digits;
    }

    public static function precisionMessage(): string
    {
        return 'Angka berisiko kehilangan presisi. Salin identifier lengkap dari sumber asli dan masukkan sebagai teks.';
    }

    private static function normalize(string $value, int $maxBytes): string
    {
        if (! mb_check_encoding($value, 'UTF-8') || preg_match('/\p{Cc}/u', $value) === 1) {
            throw new InvalidArgumentException('Gunakan teks UTF-8 yang valid tanpa karakter kontrol seperti tab atau baris baru.');
        }

        $value = preg_replace('/\A\p{Z}+|\p{Z}+\z/u', '', $value);
        if ($value === null || $value === '' || strlen($value) > $maxBytes) {
            throw new InvalidArgumentException("Isi identifier dengan 1 sampai {$maxBytes} byte setelah spasi di awal dan akhir dihapus.");
        }

        return $value;
    }
}
