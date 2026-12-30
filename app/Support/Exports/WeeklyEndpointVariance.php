<?php

namespace App\Support\Exports;

use App\Support\Monthly\MonthlyDecimal;

final class WeeklyEndpointVariance
{
    public static function endpoints(array $snapshots): array
    {
        $snapshots = array_values($snapshots);
        usort($snapshots, static fn (array $a, array $b): int => [$a['SnapshotDate'], (int) $a['SnapshotVersionId']] <=> [$b['SnapshotDate'], (int) $b['SnapshotVersionId']]);

        $byDate = [];
        foreach ($snapshots as $snapshot) {
            $byDate[$snapshot['SnapshotDate']] = $snapshot;
        }
        $snapshots = array_values($byDate);
        $timeline = [];
        foreach ($snapshots as $snapshot) {
            $timeline[(int) $snapshot['SnapshotVersionId']] = $snapshot['ActualUntilDate'] ?? null;
        }

        $count = count($snapshots);
        $last = $snapshots[$count - 1] ?? null;
        $previous = $snapshots[$count - 2] ?? null;

        return [
            'first' => $previous === null ? null : (int) $previous['SnapshotVersionId'],
            'last' => $last === null ? null : (int) $last['SnapshotVersionId'],
            'actual_until' => $last['ActualUntilDate'] ?? null,
            'timeline' => $timeline,
        ];
    }

    /** @return array{?int, ?int} previous and current comparison versions */
    private static function comparisonPair(string $sr, array $endpoints): array
    {
        $previous = null;
        foreach ($endpoints['timeline'] ?? [] as $version => $actualUntil) {
            if ($actualUntil !== null && $sr <= $actualUntil) {
                return [$previous, (int) $version];
            }
            $previous = (int) $version;
        }
        return [$endpoints['first'], $endpoints['last']];
    }

    public static function record(array &$state, array $row, array $endpoints): void
    {
        $sr = $row['SrIssueDate'];
        if ($sr === null || $row['_column'] === null) {
            return;
        }
        $key = json_encode([$sr, $row['_column']], JSON_THROW_ON_ERROR);
        $state['periods'][$key] = ['key' => $row['_column'], 'sr' => $sr];
        if (! $row['_isOrder']) {
            return;
        }

        $version = (int) $row['SnapshotVersionId'];
        if (isset($endpoints['timeline'])) {
            if (! array_key_exists($version, $endpoints['timeline'])) {
                return;
            }
        } elseif ($version !== $endpoints['first'] && $version !== $endpoints['last']) {
            return;
        }
        $state['ids'][$version][(int) $row['ProductId']] = true;
        $state['identities'][$version][json_encode([$row['Family'], $row['CvCode']], JSON_THROW_ON_ERROR)] = true;
        $state['period_pairs'][$sr] ??= self::comparisonPair($sr, $endpoints);
        [$previous, $current] = $state['period_pairs'][$sr];
        if ($previous === null || $current === null || $previous === $current
            || ($version !== $previous && $version !== $current)) {
            return;
        }
        $periods = &$state['values'][$version];
        $periods ??= [];
        $periods[$key] = array_key_exists($key, $periods) ? null : $row['OriginalQty'];
        unset($periods);
    }

    public static function summarize(array $state, array $endpoints): array
    {
        $summary = [];
        foreach ($state['periods'] ?? [] as $key => $period) {
            [$previous, $current] = $state['period_pairs'][$period['sr']] ?? self::comparisonPair($period['sr'], $endpoints);
            $valid = $previous !== null && $current !== null && $previous !== $current
                && count($state['ids'][$previous] ?? []) === 1 && count($state['ids'][$current] ?? []) === 1
                && count($state['identities'][$previous] ?? []) === 1 && count($state['identities'][$current] ?? []) === 1;
            $before = $valid ? ($state['values'][$previous][$key] ?? null) : null;
            $after = $valid ? ($state['values'][$current][$key] ?? null) : null;
            if ($before !== null && $after !== null) {
                $delta = MonthlyDecimal::subtract($after, $before);
                $percent = ExcelReportNumbers::zero($before) ? 'N/A' : ExcelReportNumbers::ratio($delta, $before);
            } else {
                $delta = $percent = 'N/A';
            }
            $summary[$key] = ['key' => $period['key'], 'delta' => $delta, 'percent' => $percent];
        }

        return $summary;
    }
}
