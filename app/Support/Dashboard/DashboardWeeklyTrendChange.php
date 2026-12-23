<?php

namespace App\Support\Dashboard;

use DateTimeImmutable;

/** Week-on-week change in the same Qty series displayed by Order Trend. */
final class DashboardWeeklyTrendChange
{
    public static function fromTrend(array $history, ?array $previous = null): array
    {
        $points = [];
        foreach ($history as $row) {
            $consecutive = $previous !== null && self::consecutive($previous, $row);
            $old = $consecutive && $previous['qty'] !== null ? (string) $previous['qty'] : null;
            $current = $row['qty'] === null ? null : (string) $row['qty'];
            $comparison = DashboardPeriodComparison::totals($old, $current);
            $point = array_intersect_key($row, array_flip([
                'date', 'week', 'label', 'time_chart_week', 'sr_dates', 'etd_dates', 'etd_missing',
            ]));
            $points[] = [
                ...$point,
                'previous_date' => $consecutive ? $previous['date'] : null,
                'previous_qty' => $old,
                'current_qty' => $current,
                'variance' => $comparison['net_variance'],
                'rate' => $comparison['variance_rate'],
            ];
            $previous = $row;
        }

        return $points;
    }

    private static function consecutive(array $previous, array $current): bool
    {
        if (isset($current['time_chart_week'])) {
            if (isset($previous['time_chart_week'])) {
                return (int) $current['time_chart_week'] === (int) $previous['time_chart_week'] + 1;
            }

            // Only W1 may use a verified outside-month calendar week.
            return (int) $current['time_chart_week'] === 1 && ($previous['week'] ?? false) === true
                && (new DateTimeImmutable($previous['date']))->modify('monday this week')->modify('+7 days')->format('Y-m-d')
                    === (new DateTimeImmutable($current['date']))->modify('monday this week')->format('Y-m-d');
        }

        return (new DateTimeImmutable($previous['date']))->modify('+7 days')->format('Y-m-d') === $current['date'];
    }
}
