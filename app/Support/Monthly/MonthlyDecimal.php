<?php

namespace App\Support\Monthly;

use LogicException;

final class MonthlyDecimal
{
    private const int SCALE = 3;

    public static function add(string $left, string $right): string
    {
        return self::format(self::addIntegers(self::minorUnits($left), self::minorUnits($right)));
    }

    public static function subtract(string $left, string $right): string
    {
        $rightUnits = self::minorUnits($right);
        if ($rightUnits !== '0') {
            $rightUnits = str_starts_with($rightUnits, '-') ? substr($rightUnits, 1) : '-'.$rightUnits;
        }

        return self::format(self::addIntegers(self::minorUnits($left), $rightUnits));
    }

    public static function compare(string $left, string $right): int
    {
        $a = self::minorUnits($left);
        $b = self::minorUnits($right);
        $aNegative = str_starts_with($a, '-');
        $bNegative = str_starts_with($b, '-');
        if ($aNegative !== $bNegative) {
            return $aNegative ? -1 : 1;
        }

        $comparison = self::compareIntegers(ltrim($a, '-'), ltrim($b, '-'));

        return $aNegative ? -$comparison : $comparison;
    }

    public static function percentage(string $variance, string $denominator): ?string
    {
        $numerator = self::minorUnits($variance);
        $divisor = self::minorUnits($denominator);
        if ($divisor === '0') {
            return null;
        }

        $negative = str_starts_with($numerator, '-') !== str_starts_with($divisor, '-');
        $numerator = self::multiplySmall(ltrim($numerator, '-'), 100);
        $divisor = ltrim($divisor, '-');
        [$whole, $remainder] = self::divide($numerator, $divisor);

        $fraction = '';
        for ($position = 0; $position < 13; $position++) {
            [$digit, $remainder] = self::divideDigit(self::multiplySmall($remainder, 10), $divisor);
            $fraction .= (string) $digit;
        }

        $roundUp = (int) $fraction[12] >= 5;
        $fraction = substr($fraction, 0, 12);
        if ($roundUp) {
            [$whole, $fraction] = self::roundFraction($whole, $fraction);
        }
        $fraction = rtrim($fraction, '0');
        $result = ltrim($whole, '0') ?: '0';
        if ($fraction !== '') {
            $result .= '.'.$fraction;
        }

        return $negative && $result !== '0' ? '-'.$result : $result;
    }

    private static function minorUnits(string $value): string
    {
        $value = trim($value);
        if (preg_match(
            '/\A([+-]?)(?:(\d+)(?:\.(\d*))?|\.(\d+))(?:[eE]([+-]?\d+))?\z/D',
            $value,
            $matches,
            PREG_UNMATCHED_AS_NULL,
        ) !== 1) {
            throw new LogicException(
                'Monthly Qty is not a decimal numeric string: '.var_export($value, true),
            );
        }

        $exponentText = $matches[5] ?? '0';
        if (strlen(ltrim($exponentText, '+-0')) > 2) {
            throw new LogicException('Monthly Qty exponent is outside the supported database decimal range.');
        }
        $exponent = (int) $exponentText;
        if (abs($exponent) > 38) {
            throw new LogicException('Monthly Qty exponent is outside the supported database decimal range.');
        }

        $integer = $matches[2] ?? '0';
        $fraction = $matches[4] ?? $matches[3] ?? '';
        $digits = ltrim($integer.$fraction, '0') ?: '0';
        $unitShift = self::SCALE - strlen($fraction) + $exponent;
        if ($unitShift >= 0) {
            $units = $digits.str_repeat('0', $unitShift);
        } else {
            $removeDigits = -$unitShift;
            $digits = str_pad($digits, $removeDigits + 1, '0', STR_PAD_LEFT);
            $discarded = substr($digits, -$removeDigits);
            if (trim($discarded, '0') !== '') {
                throw new LogicException(
                    'Monthly Qty has non-zero precision beyond scale 3: '.var_export($value, true),
                );
            }
            $units = substr($digits, 0, strlen($digits) - $removeDigits);
            $units = ltrim($units, '0') ?: '0';
        }

        // Canonicalize zero after scaling, including 0, -0, .000 and 0E+3.
        // Division must never receive a non-canonical zero denominator.
        $units = ltrim($units, '0') ?: '0';

        return $matches[1] === '-' && $units !== '0' ? '-'.$units : $units;
    }

    private static function format(string $units): string
    {
        $negative = str_starts_with($units, '-');
        $digits = str_pad(ltrim($units, '-'), self::SCALE + 1, '0', STR_PAD_LEFT);
        $whole = substr($digits, 0, -self::SCALE);
        $fraction = substr($digits, -self::SCALE);

        return ($negative ? '-' : '').$whole.'.'.$fraction;
    }

    private static function addIntegers(string $left, string $right): string
    {
        $leftNegative = str_starts_with($left, '-');
        $rightNegative = str_starts_with($right, '-');
        $left = ltrim($left, '-');
        $right = ltrim($right, '-');

        if ($leftNegative === $rightNegative) {
            $sum = self::addMagnitudes($left, $right);

            return $leftNegative && $sum !== '0' ? '-'.$sum : $sum;
        }

        $comparison = self::compareIntegers($left, $right);
        if ($comparison === 0) {
            return '0';
        }
        $sum = $comparison > 0
            ? self::subtractMagnitudes($left, $right)
            : self::subtractMagnitudes($right, $left);
        $negative = $comparison > 0 ? $leftNegative : $rightNegative;

        return $negative ? '-'.$sum : $sum;
    }

    private static function addMagnitudes(string $left, string $right): string
    {
        $length = max(strlen($left), strlen($right));
        $left = str_pad($left, $length, '0', STR_PAD_LEFT);
        $right = str_pad($right, $length, '0', STR_PAD_LEFT);
        $carry = 0;
        $sum = '';
        for ($index = $length - 1; $index >= 0; $index--) {
            $digit = (int) $left[$index] + (int) $right[$index] + $carry;
            $sum = (string) ($digit % 10).$sum;
            $carry = intdiv($digit, 10);
        }

        return ltrim(($carry > 0 ? (string) $carry : '').$sum, '0') ?: '0';
    }

    private static function subtractMagnitudes(string $left, string $right): string
    {
        $right = str_pad($right, strlen($left), '0', STR_PAD_LEFT);
        $borrow = 0;
        for ($index = strlen($left) - 1; $index >= 0; $index--) {
            $digit = (int) $left[$index] - (int) $right[$index] - $borrow;
            $borrow = $digit < 0 ? 1 : 0;
            $left[$index] = (string) ($digit < 0 ? $digit + 10 : $digit);
        }

        return ltrim($left, '0') ?: '0';
    }

    private static function compareIntegers(string $left, string $right): int
    {
        $left = ltrim($left, '0') ?: '0';
        $right = ltrim($right, '0') ?: '0';

        return strlen($left) <=> strlen($right) ?: strcmp($left, $right);
    }

    private static function multiplySmall(string $value, int $multiplier): string
    {
        $carry = 0;
        $product = '';
        for ($index = strlen($value) - 1; $index >= 0; $index--) {
            $digit = (int) $value[$index] * $multiplier + $carry;
            $product = (string) ($digit % 10).$product;
            $carry = intdiv($digit, 10);
        }

        return ltrim(($carry > 0 ? (string) $carry : '').$product, '0') ?: '0';
    }

    /** @return array{string, string} */
    private static function divide(string $numerator, string $denominator): array
    {
        $quotient = '';
        $remainder = '0';
        foreach (str_split($numerator) as $digit) {
            [$part, $remainder] = self::divideDigit(ltrim($remainder.$digit, '0') ?: '0', $denominator);
            $quotient .= (string) $part;
        }

        return [ltrim($quotient, '0') ?: '0', $remainder];
    }

    /** @return array{int, string} */
    private static function divideDigit(string $numerator, string $denominator): array
    {
        $digit = 0;
        while (self::compareIntegers($numerator, $denominator) >= 0) {
            $numerator = self::subtractMagnitudes($numerator, $denominator);
            $digit++;
        }

        return [$digit, $numerator];
    }

    /** @return array{string, string} */
    private static function roundFraction(string $whole, string $fraction): array
    {
        for ($index = strlen($fraction) - 1; $index >= 0; $index--) {
            if ($fraction[$index] !== '9') {
                $fraction[$index] = (string) ((int) $fraction[$index] + 1);

                return [$whole, $fraction];
            }
            $fraction[$index] = '0';
        }

        return [self::addMagnitudes($whole, '1'), $fraction];
    }
}
