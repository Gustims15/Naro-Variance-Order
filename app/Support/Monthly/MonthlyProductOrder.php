<?php

namespace App\Support\Monthly;

/** Preserve the source spreadsheet's product sequence within each model/month. */
final class MonthlyProductOrder
{
    public static function record(array &$anchors, string $key, ?string $date, int $version, ?int $sourceRow, int $productId): void
    {
        $candidate = [$date ?? '', $version, $sourceRow ?? PHP_INT_MAX, $productId];
        if (! isset($anchors[$key]) || self::compare($candidate, $anchors[$key]) < 0) {
            $anchors[$key] = $candidate;
        }
    }

    public static function sort(array &$products, array $anchors): void
    {
        uksort($products, static function (string $a, string $b) use ($anchors): int {
            if (! isset($anchors[$a], $anchors[$b])) {
                // Products without a source row must not outrank known source order.
                return (isset($anchors[$b]) <=> isset($anchors[$a])) ?: strnatcmp($a, $b);
            }

            return self::compare($anchors[$a], $anchors[$b]) ?: strcmp($a, $b);
        });
    }

    private static function compare(array $a, array $b): int
    {
        // Latest snapshot first; then original Excel row and stable product ID.
        return ([$b[0], $b[1]] <=> [$a[0], $a[1]]) ?: ([$a[2], $a[3]] <=> [$b[2], $b[3]]);
    }
}
