<?php

namespace App\Support\Monthly;

/** Monthly export comparisons, based on pinned snapshot dates rather than available product rows. */
final class MonthlyReportComparison
{
    /** @return list<int|string> one newest-version key per distinct snapshot date */
    public static function orderedKeys(array $snapshots): array
    {
        $keys = array_keys($snapshots);
        usort($keys, static fn ($a, $b): int => [$snapshots[$a]['snapshot_date'], (int) $snapshots[$a]['snapshot_version_id']]
            <=> [$snapshots[$b]['snapshot_date'], (int) $snapshots[$b]['snapshot_version_id']]);
        $byDate = [];
        foreach ($keys as $key) {
            $byDate[$snapshots[$key]['snapshot_date']] = $key;
        }

        return array_values($byDate);
    }

    /** @return array{int|string|null, int|string|null} */
    public static function latestPair(array $snapshots): array
    {
        $keys = self::orderedKeys($snapshots);
        $count = count($keys);

        return [$keys[$count - 2] ?? null, $keys[$count - 1] ?? null];
    }

    /**
     * Compare exactly the displayed, filtered monthly totals (valid_qty).
     * Product-level comparability is intentionally not a prerequisite.
     */
    public static function snapshotTotalComparison(array $totals): array
    {
        [$previousKey, $latestKey] = self::latestPair($totals);
        $previous = $previousKey === null ? null : $totals[$previousKey];
        $latest = $latestKey === null ? null : $totals[$latestKey];
        $before = $previous['valid_qty'] ?? null;
        $after = $latest['valid_qty'] ?? null;
        $delta = $before !== null && $after !== null
            ? MonthlyDecimal::subtract($after, $before)
            : null;

        return [
            'previous' => $previous,
            'latest' => $latest,
            'initial_qty' => $before,
            'latest_qty' => $after,
            'variance_qty' => $delta,
            'percentage' => $delta === null ? null : MonthlyDecimal::percentage($delta, $before),
        ];
    }

    /** The month-specific timeline: never derive this from a single product. */
    public static function timeline(array $sourceSnapshots, array $snapshots): array
    {
        $timeline = [];
        foreach ($sourceSnapshots as $snapshot) {
            $id = (int) $snapshot['snapshot_version_id'];
            if (isset($snapshots[$id])) {
                $timeline[$id] = $snapshot + [
                    'actual_until_date' => $snapshots[$id]['actual_until_date'] ?? null,
                ];
            }
        }
        $ordered = [];
        foreach (self::orderedKeys($timeline) as $key) {
            $ordered[$key] = $timeline[$key];
        }

        return $ordered;
    }

    /** Precompute comparison versions once per displayed month, not once per product. */
    public static function periodPairs(array $periods, array $timeline): array
    {
        $latestPair = self::latestPair($timeline);
        $pairs = [];
        foreach ($periods as $key => [$week, $sr, $etd]) {
            if ($week === null || $week < 1 || $sr === null) {
                $pairs[$key] = [null, null];
                continue;
            }
            $pairs[$key] = $latestPair;
            $previous = null;
            foreach ($timeline as $version => $snapshot) {
                $cutoff = $snapshot['actual_until_date'] ?? null;
                if ($cutoff !== null && $sr <= $cutoff) {
                    $pairs[$key] = [$previous, $version];
                    break;
                }
                $previous = $version;
            }
        }

        return $pairs;
    }

    /** Track only the relevant Qty for each period, and identity ambiguity per version. */
    public static function record(array &$state, string $key, array $detail, array $pairs, array $timeline): void
    {
        $version = (int) $detail[4];
        if (! isset($timeline[$version])) {
            return;
        }
        $state['ids'][$version][(string) ($detail[21] ?? 'unknown')] = true;
        $state['identities'][$version][json_encode([$detail[10], $detail[11], $detail[12], $detail[13], $detail[20]], JSON_THROW_ON_ERROR)] = true;
        [$previous, $current] = $pairs[$key] ?? [null, null];
        if ($previous === null || $current === null || ($version !== $previous && $version !== $current)) {
            return;
        }
        $rows = &$state['values'][$version];
        $rows ??= [];
        if (array_key_exists($key, $rows)) {
            $rows[$key] = ['qty' => null, 'status' => 'AMBIGUOUS_MATCH'];
        } else {
            $rows[$key] = ['qty' => $detail[16], 'status' => $detail[16] === null ? 'QTY_MISSING' : 'COMPARABLE'];
        }
        unset($rows);
    }

    public static function summarize(array $state, array $pairs, array $timeline): array
    {
        $result = [];
        foreach ($pairs as $key => [$previous, $current]) {
            $before = $after = null;
            $status = 'NO_COMPARATOR';
            if ($previous !== null && $current !== null && $previous !== $current) {
                $before = $state['values'][$previous][$key] ?? null;
                $after = $state['values'][$current][$key] ?? null;
                $status = match (true) {
                    $before === null => 'PERIOD_MISSING_IN_PREVIOUS',
                    $after === null => 'PERIOD_MISSING_IN_CURRENT',
                    ($timeline[$previous]['invalid_metadata'] ?? false)
                        || ($timeline[$current]['invalid_metadata'] ?? false)
                        || ($timeline[$previous]['duplicate_period_key'] ?? false)
                        || ($timeline[$current]['duplicate_period_key'] ?? false) => 'INVALID_PERIOD_METADATA',
                    count($state['ids'][$previous] ?? []) !== 1
                        || count($state['ids'][$current] ?? []) !== 1
                        || isset($state['ids'][$previous]['unknown'])
                        || isset($state['ids'][$current]['unknown'])
                        || count($state['identities'][$previous] ?? []) !== 1
                        || count($state['identities'][$current] ?? []) !== 1 => 'AMBIGUOUS_PRODUCT',
                    $before['status'] !== 'COMPARABLE' => $before['status'],
                    $after['status'] !== 'COMPARABLE' => $after['status'],
                    default => 'COMPARABLE',
                };
            }
            $delta = $status === 'COMPARABLE' ? MonthlyDecimal::subtract($after['qty'], $before['qty']) : null;
            $result[$key] = [
                'delta' => $delta,
                'percentage' => $delta === null ? null : MonthlyDecimal::percentage($delta, $before['qty']),
                'status' => $status,
            ];
        }

        return $result;
    }
}
