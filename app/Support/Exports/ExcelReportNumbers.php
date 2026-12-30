<?php

namespace App\Support\Exports;

use LogicException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

final class ExcelReportNumbers
{
    public static function write(Worksheet $sheet, string|Cell $cell, ?string $value, bool $percent = false): ?Cell
    {
        if ($value === null) {
            return null;
        }
        if ($value === 'UNPLANNED') {
            return ($cell instanceof Cell ? $cell : $sheet->getCell($cell))->setValueExplicit($value, DataType::TYPE_STRING);
        }
        if (! self::canStream($value)) {
            if ($percent) {
                $negative = str_starts_with($value, '-');
                [$whole, $fraction] = array_pad(explode('.', ltrim($value, '-')), 2, '');
                $fraction = str_pad($fraction, 2, '0');
                $whole = ltrim($whole.substr($fraction, 0, 2), '0') ?: '0';
                $tail = rtrim(substr($fraction, 2), '0');
                $value = ($negative ? '-' : '').$whole.($tail === '' ? '' : '.'.$tail).'%';
            }

            return ($cell instanceof Cell ? $cell : $sheet->getCell($cell))->setValueExplicit($value, DataType::TYPE_STRING);
        }

        return ($cell instanceof Cell ? $cell : $sheet->getCell($cell))->setValueExplicit($value, DataType::TYPE_NUMERIC);
    }

    public static function canStream(string $value): bool
    {
        if ($value === 'UNPLANNED') {
            return false;
        }
        self::validate($value);

        return strlen(ltrim(str_replace(['-', '.'], '', $value), '0')) <= 15;
    }

    public static function zero(string $value): bool
    {
        self::validate($value);

        return trim($value, '-0.') === '';
    }

    public static function ratio(string $delta, string $forecast): string
    {
        self::validate($delta);
        self::validate($forecast);
        if (self::zero($forecast)) {
            throw new LogicException('Zero forecast must be classified before division.');
        }
        [$a, $af] = array_pad(explode('.', ltrim($delta, '-')), 2, '');
        [$b, $bf] = array_pad(explode('.', ltrim($forecast, '-')), 2, '');
        $scale = max(strlen($af), strlen($bf));
        $numerator = ltrim($a.str_pad($af, $scale, '0'), '0') ?: '0';
        $denominator = ltrim($b.str_pad($bf, $scale, '0'), '0') ?: '0';
        if ($numerator === '0') {
            return '0';
        }
        if (PHP_INT_SIZE >= 8 && strlen($numerator) <= 18 && strlen($denominator) <= 18
            && (int) $denominator <= intdiv(PHP_INT_MAX, 10)) {
            $dividend = (int) $numerator;
            $divisor = (int) $denominator;
            $whole = intdiv($dividend, $divisor);
            $rest = $dividend % $divisor;
            $digits = 0;
            for ($i = 0; $i < 12; $i++) {
                $rest *= 10;
                $digits = $digits * 10 + intdiv($rest, $divisor);
                $rest %= $divisor;
            }
            if ($rest * 2 >= $divisor) {
                $digits++;
                if ($digits === 1000000000000) {
                    $whole++;
                    $digits = 0;
                }
            }
            $fraction = rtrim(str_pad((string) $digits, 12, '0', STR_PAD_LEFT), '0');
            $value = (string) $whole.($fraction === '' ? '' : '.'.$fraction);
            $negative = str_starts_with($delta, '-') !== str_starts_with($forecast, '-');

            return $negative && $value !== '0' ? '-'.$value : $value;
        }
        $remainder = '0';
        $quotient = '';
        foreach (str_split($numerator.str_repeat('0', 13)) as $digit) {
            $remainder = ltrim($remainder.$digit, '0') ?: '0';
            $part = 0;
            while (self::compare($remainder, $denominator) >= 0) {
                $remainder = self::subtract($remainder, $denominator);
                $part++;
            }
            $quotient .= (string) $part;
        }
        $round = (int) substr($quotient, -1) >= 5;
        $quotient = substr($quotient, 0, -1);
        if ($round) {
            for ($i = strlen($quotient) - 1; $i >= 0; $i--) {
                if ($quotient[$i] !== '9') {
                    $quotient[$i] = (string) ((int) $quotient[$i] + 1);
                    break;
                }
                $quotient[$i] = '0';
            }
            if ($i < 0) {
                $quotient = '1'.$quotient;
            }
        }
        $whole = ltrim(substr($quotient, 0, -12), '0') ?: '0';
        $fraction = rtrim(substr($quotient, -12), '0');
        $value = $whole.($fraction === '' ? '' : '.'.$fraction);
        $negative = str_starts_with($delta, '-') !== str_starts_with($forecast, '-');

        return $negative && ! self::zero($value) ? '-'.$value : $value;
    }

    private static function validate(string $value): void
    {
        if (preg_match('/\A-?(?:\d+(?:\.\d+)?|\.\d+)\z/D', $value) !== 1) {
            throw new LogicException('Expected an exact database decimal.');
        }
    }

    private static function compare(string $a, string $b): int
    {
        return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
    }

    private static function subtract(string $a, string $b): string
    {
        $b = str_pad($b, strlen($a), '0', STR_PAD_LEFT);
        $borrow = 0;
        for ($i = strlen($a) - 1; $i >= 0; $i--) {
            $digit = (int) $a[$i] - (int) $b[$i] - $borrow;
            $borrow = $digit < 0 ? 1 : 0;
            $a[$i] = (string) ($digit < 0 ? $digit + 10 : $digit);
        }

        return ltrim($a, '0') ?: '0';
    }
}
