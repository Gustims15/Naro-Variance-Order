<?php

namespace App\Support\Exports;

use App\Support\Monthly\MonthlyDecimal;

/**
 * Shared presentation rule for historical Qty/Cum revisions.
 * Period maps contain only unique, displayed order records.
 */
final class HistoricalOrderHighlight
{
    public const string REVISED_FILL = 'FFFF00';

    public static function baseFill(?string $sr, ?string $actual): ?string
    {
        return $actual === null ? 'E7E6E6' : ($sr === $actual ? '9DC3E6' : null);
    }

    public static function record(array &$periods, string $key, ?string $sr, ?string $qty, ?string $cum): void
    {
        // A duplicate in either snapshot makes its physical report column ambiguous.
        $periods[$key] = array_key_exists($key, $periods) ? null : [$sr, $qty, $cum];
    }

    /** @return array{?string, ?string} */
    public static function previous(array $current, array $previous, string $key, ?string $sr, ?string $actual): array
    {
        if ($actual === null || $sr === null || $sr >= $actual
            || ! isset($current[$key], $previous[$key])
            || $previous[$key][0] !== $sr) {
            return [null, null];
        }

        return [$previous[$key][1], $previous[$key][2]];
    }

    public static function changed(?string $value, ?string $previous): bool
    {
        return $value !== null && $previous !== null
            && MonthlyDecimal::compare($value, $previous) !== 0;
    }
}
