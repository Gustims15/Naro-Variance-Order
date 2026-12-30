<?php

namespace App\Support\Dashboard;

final class WeeklyForecastActual
{
    public static function select(array $periods, string $start, string $end): array
    {
        $groups = [];
        foreach ($periods as $period) {
            $date = substr((string) $period->SrIssueDate, 0, 10);
            if ($date < $start || $date > $end) {
                continue;
            }
            $scope = $period->CarMakerId.':'.$period->CarModelId;
            $groups[$date][$scope][(int) $period->VersionId][] = $period;
        }

        ksort($groups, SORT_STRING);
        $selected = [];
        foreach ($groups as $date => $scopes) {
            $selected[$date] = ['forecast' => [], 'actual' => []];
            foreach ($scopes as $versions) {
                usort($versions, static fn (array $a, array $b): int =>
                    strcmp((string) $a[0]->SnapshotDate, (string) $b[0]->SnapshotDate)
                    ?: (int) $a[0]->VersionId <=> (int) $b[0]->VersionId);
                $forecast = $actual = [];
                foreach ($versions as $headers) {
                    $until = $headers[0]->ActualUntilDate;
                    if ($until === null) {
                        continue;
                    }
                    if ($date <= substr((string) $until, 0, 10)) {
                        $actual = $headers;
                    } elseif ($actual === []) {
                        $forecast = $headers;
                    }
                }
                foreach (['forecast' => $forecast, 'actual' => $actual] as $field => $headers) {
                    foreach ($headers as $header) {
                        $selected[$date][$field][] = $header;
                    }
                }
            }
        }

        return $selected;
    }

    public static function rows(array $selected, array $quantities): array
    {
        $rows = [];
        foreach ($selected as $date => $fields) {
            $point = ['date' => $date, 'forecast' => null, 'actual' => null];
            $headers = [];
            foreach ($fields as $field => $periods) {
                if ($periods === [] || ! DashboardPeriodComparison::sameWeeklyPeriods($periods, $periods)) {
                    continue;
                }
                $point[$field] = DashboardPeriodComparison::periodTotal($periods, $quantities);
                if ($point[$field] === null) {
                    continue;
                }
                $headers = array_merge($headers, $periods);
            }
            $rows[] = $point + ['sr_dates' => [$date]] + DashboardImportDates::fromPeriods($headers);
        }

        return $rows;
    }
}
