<?php

namespace App\Support\Exports;

use App\Support\Monthly\MonthlyDecimal;

/** Compare original Qty at the selected output snapshot endpoints, not stored Actual events. */
final class WeeklyEndpointVariance
{
    public static function endpoints(array $snapshots): array
    {
        $snapshots = array_values($snapshots);
        usort($snapshots, static fn(array $a, array $b): int =>
            [$a['SnapshotDate'], (int)$a['SnapshotVersionId']] <=> [$b['SnapshotDate'], (int)$b['SnapshotVersionId']]);
        if ($snapshots === []) {
            return ['first' => null, 'last' => null, 'actual_until' => null];
        }

        $first = $snapshots[0];
        $last = $snapshots[count($snapshots) - 1];

        return [
            'first' => (int)$first['SnapshotVersionId'],
            'last' => (int)$last['SnapshotVersionId'],
            'actual_until' => $last['ActualUntilDate'] ?? null,
        ];
    }

    public static function record(array &$state, array $row, array $endpoints): void
    {
        $sr = $row['SrIssueDate'];
        if ($sr === null || $row['_column'] === null) {
            return;
        }
        $key = json_encode([$sr, $row['_column']], JSON_THROW_ON_ERROR);
        $state['periods'][$key] = ['key' => $row['_column'], 'sr' => $sr];
        if (!$row['_isOrder'] || $endpoints['first'] === $endpoints['last']) {
            return;
        }
        $version = (int)$row['SnapshotVersionId'];
        if ($version !== $endpoints['first'] && $version !== $endpoints['last']) {
            return;
        }
        $state['ids'][$version][(int)$row['ProductId']] = true;
        $state['identities'][$version][json_encode([$row['Family'], $row['CvCode']], JSON_THROW_ON_ERROR)] = true;
        $periods = &$state['values'][$version];
        $periods ??= [];
        // Multiple physical records in one SR/ETD are ambiguous, even if equal.
        $periods[$key] = array_key_exists($key, $periods) ? null : $row['OriginalQty'];
        unset($periods);
    }

    public static function summarize(array $state, array $endpoints): array
    {
        $first = $endpoints['first'];
        $last = $endpoints['last'];
        $cutoff = $endpoints['actual_until'];
        $valid = $first !== null && $last !== null && $first !== $last
            && count($state['ids'][$first] ?? []) === 1 && count($state['ids'][$last] ?? []) === 1
            && count($state['identities'][$first] ?? []) === 1 && count($state['identities'][$last] ?? []) === 1;
        $summary = [];
        foreach ($state['periods'] ?? [] as $key => $period) {
            $delta = $percent = null;
            if ($cutoff !== null && $period['sr'] <= $cutoff) {
                $before = $state['values'][$first][$key] ?? null;
                $after = $state['values'][$last][$key] ?? null;
                if ($valid && $before !== null && $after !== null) {
                    $delta = MonthlyDecimal::subtract($after, $before);
                    $percent = ExcelReportNumbers::zero($before) ? 'N/A' : ExcelReportNumbers::ratio($delta, $before);
                } else {
                    $delta = $percent = 'N/A';
                }
            }
            $summary[$key] = ['key' => $period['key'], 'delta' => $delta, 'percent' => $percent];
        }

        return $summary;
    }
}
