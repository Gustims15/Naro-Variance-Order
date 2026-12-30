<?php

namespace App\Support\Dashboard;

use App\Support\Exports\ExcelReportNumbers;
use App\Support\Monthly\MonthlyDecimal;

final class DashboardPeriodComparison
{
    public static function totals(?string $previous, ?string $current, array $sources = []): array
    {
        $delta = $previous === null || $current === null ? null : MonthlyDecimal::subtract($current, $previous);

        return [
            'previous_qty' => $previous,
            'current_qty' => $current,
            'net_variance' => $delta,
            'variance_rate' => $delta === null || ExcelReportNumbers::zero($previous)
                ? null : ExcelReportNumbers::ratio($delta, $previous),
            'sources' => $sources,
        ];
    }

    public static function periodTotal(array $periods, array $quantities): ?string
    {
        if ($periods === []) {
            return null;
        }
        $total = '0';
        foreach ($periods as $period) {
            $qty = $quantities[(int) $period->PeriodId] ?? null;
            if ($qty === null) {
                return null;
            }
            $total = MonthlyDecimal::add($total, (string) $qty);
        }

        return $total;
    }

    private static function weeklyDateKey(object $period): string
    {
        return json_encode([(int) $period->CarMakerId, (int) $period->CarModelId,
            substr((string) $period->SrIssueDate, 0, 10)], JSON_THROW_ON_ERROR);
    }

    public static function previousWeeklyPeriods(array $after, array $candidates): array
    {
        if (! self::sameWeeklyPeriods($after, $after)) {
            return [];
        }
        $current = [];
        foreach ($after as $period) {
            $key = self::weeklyDateKey($period);
            if (isset($current[$key]) && (int) $current[$key]->VersionId !== (int) $period->VersionId) {
                return [];
            }
            $current[$key] = $period;
        }
        $previous = [];
        foreach ($candidates as $period) {
            $key = self::weeklyDateKey($period);
            if (! isset($current[$key]) || (string) $period->SnapshotDate >= (string) $current[$key]->SnapshotDate) {
                continue;
            }
            $date = (string) $period->SnapshotDate;
            $version = (int) $period->VersionId;
            if (! isset($previous[$key]) || $date > $previous[$key]['date']
                || ($date === $previous[$key]['date'] && $version > $previous[$key]['version'])) {
                $previous[$key] = ['date' => $date, 'version' => $version, 'periods' => []];
            }
            if ($previous[$key]['version'] === $version) {
                $previous[$key]['periods'][] = $period;
            }
        }
        if (array_diff_key($current, $previous) !== []) {
            return [];
        }
        $before = array_merge(...array_column($previous, 'periods'));

        return self::sameWeeklyPeriods($after, $before) ? $before : [];
    }

    public static function weeklyBaselinePeriods(array $after, array $candidates, array $latestVersionIds): array
    {
        if ($latestVersionIds === [] || ! self::sameWeeklyPeriods($after, $after)) {
            return [];
        }
        $historical = $latest = [];
        foreach ($after as $period) {
            if (in_array((int) $period->VersionId, $latestVersionIds, true)) {
                $latest[] = $period;
            } else {
                $historical[] = $period;
            }
        }
        if ($latest === []) {
            return $after;
        }
        $previous = self::previousWeeklyPeriods($latest, $candidates);
        if ($previous === []) {
            return [];
        }
        $before = array_merge($historical, $previous);

        return self::sameWeeklyPeriods($after, $before) ? $before : [];
    }

    public static function weeklySources(array $after, array $before): array
    {
        $previous = [];
        foreach ($before as $period) {
            $previous[self::weeklyDateKey($period)] = $period;
        }
        $sources = [];
        foreach ($after as $period) {
            $old = $previous[self::weeklyDateKey($period)];
            $key = json_encode([$period->CarMakerId, $period->CarModelId, $period->VersionId, $old->VersionId], JSON_THROW_ON_ERROR);
            $sources[$key] = [
                'carmaker' => $period->CarMakerName,
                'current' => substr((string) $period->SnapshotDate, 0, 10),
                'previous' => substr((string) $old->SnapshotDate, 0, 10),
            ];
        }

        return array_values($sources);
    }

    public static function alignedWeeklyTotals(array $weeks, int $selectedCount): array
    {
        $previous = $current = '0';
        $sources = [];
        foreach ($weeks as $week) {
            $previous = MonthlyDecimal::add($previous, $week['previous_qty']);
            $current = MonthlyDecimal::add($current, $week['current_qty']);
            foreach ($week['sources'] as $source) {
                $sources[json_encode($source, JSON_THROW_ON_ERROR)] = $source;
            }
        }
        $count = count($weeks);
        $comparison = self::totals($count > 0 ? $previous : null, $count > 0 ? $current : null, array_values($sources));
        $comparison['comparison_week_count'] = $count;
        if ($count > 0 && $count < $selectedCount) {
            $comparison['basis'] = 'comparable';
        }

        return $comparison;
    }

    public static function sameWeeklyPeriods(array $after, array $before): bool
    {
        $keys = static function (array $rows): ?array {
            $result = [];
            foreach ($rows as $row) {
                $key = json_encode([(int) $row->CarMakerId, (int) $row->CarModelId,
                    substr((string) $row->SrIssueDate, 0, 10),
                    $row->EtdPort === null ? null : substr((string) $row->EtdPort, 0, 10)], JSON_THROW_ON_ERROR);
                if (isset($result[$key])) {
                    return null;
                }
                $result[$key] = true;
            }
            ksort($result);

            return $result;
        };
        $a = $keys($after);
        $b = $keys($before);

        return $a !== null && $a !== [] && $a === $b;
    }
}
