<?php

namespace App\Support\Dashboard;

/** Exact imported header dates; never derive ETD from SR or week number. */
final class DashboardImportDates
{
    public static function fromPeriods(iterable $rows): array
    {
        $sr = $etd = [];
        $missing = false;
        foreach ($rows as $row) {
            if ($row->SrIssueDate !== null) {
                $sr[substr((string) $row->SrIssueDate, 0, 10)] = true;
            }
            if ($row->EtdPort === null) {
                $missing = true;
            } else {
                $etd[substr((string) $row->EtdPort, 0, 10)] = true;
            }
        }
        $sr = array_keys($sr);
        $etd = array_keys($etd);
        sort($sr, SORT_STRING);
        sort($etd, SORT_STRING);
        return ['sr_dates' => $sr, 'etd_dates' => $etd, 'etd_missing' => $missing];
    }

    public static function merge(array $left, array $right): array
    {
        $sr = array_values(array_unique([...($left['sr_dates'] ?? []), ...($right['sr_dates'] ?? [])]));
        $etd = array_values(array_unique([...($left['etd_dates'] ?? []), ...($right['etd_dates'] ?? [])]));
        sort($sr, SORT_STRING);
        sort($etd, SORT_STRING);
        return ['sr_dates' => $sr, 'etd_dates' => $etd,
            'etd_missing' => ($left['etd_missing'] ?? false) || ($right['etd_missing'] ?? false)];
    }
}
