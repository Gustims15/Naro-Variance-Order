<?php

namespace App\Support\Monthly;

use App\Support\Exports\ExcelReportNumbers;
use App\Support\Exports\ExportRejected;
use LogicException;

final class MonthlySummaryRows
{
    public const int MAX_CYCLE_MONTHS = 5;

    public static function withinCycle(int $cycle, int $period): bool
    {
        $cycleMonth = $cycle % 100;
        $periodMonth = $period % 100;
        if ($cycle < 101 || $period < 101 || $cycleMonth < 1 || $cycleMonth > 12
            || $periodMonth < 1 || $periodMonth > 12) {
            return false;
        }
        $offset = (intdiv($period, 100) - intdiv($cycle, 100)) * 12 + $periodMonth - $cycleMonth;

        return $offset >= 0 && $offset < self::MAX_CYCLE_MONTHS;
    }

    public static function months(string $start, string $end): array
    {
        [$year, $month] = array_map(intval(...), explode('-', $start));
        $months = [];
        while (($key = sprintf('%04d-%02d', $year, $month)) <= $end) {
            $months[] = $key;
            if (++$month === 13) {
                $month = 1;
                $year++;
            }
            if ($year > 9999) {
                break;
            }
        }

        return $months;
    }

    public static function timelineFromPeriods(array $periods): array
    {
        $timeline = [];
        $months = [];
        foreach ($periods as $period) {
            $cycle = (int) $period->HorizonStart;
            $month = sprintf('%04d-%02d', $period->TimeChartYear, $period->TimeChartMonth);
            if (! self::withinCycle($cycle, (int) str_replace('-', '', $month))) {
                throw new LogicException('Monthly Summary period is outside its five-month cycle.');
            }
            $key = $period->ModelId.':'.$period->VersionId;
            if (isset($timeline[$key]) && ((int) $timeline[$key]->HorizonStart !== $cycle
                || (int) $timeline[$key]->CycleWeek !== (int) $period->CycleWeek)) {
                throw new LogicException('Conflicting Monthly Summary cycle anchors.');
            }
            $timeline[$key] = $period;
            $months[$month] = true;
        }
        $months = array_keys($months);
        sort($months, SORT_STRING);

        return [array_values($timeline), $months];
    }

    public static function difference(?string $previous, ?string $latest): array
    {
        if ($previous === null || $latest === null) {
            return [null, null];
        }
        $delta = MonthlyDecimal::subtract($latest, $previous);

        return [$delta, ExcelReportNumbers::zero($previous) ? null : ExcelReportNumbers::ratio($delta, $previous)];
    }

    public static function assemble(array $timeline, iterable $totals, array $months, bool $withCv = false): array
    {
        $dates = [];
        foreach ($timeline as $row) {
            $model = (int) $row->ModelId;
            $day = substr((string) $row->SnapshotDate, 0, 10);
            if (isset($dates[$model][$day])) {
                throw new LogicException('Multiple snapshots for one CarLane and SR Issue Date.');
            }
            $dates[$model][$day] = [
                'version' => (int) $row->VersionId, 'date' => $day,
                'horizon' => (int) $row->HorizonStart, 'week' => (int) $row->CycleWeek,
            ];
        }
        foreach ($dates as &$days) {
            ksort($days, SORT_STRING);
        }
        unset($days);

        $periods = [];
        foreach ($months as $month) {
            $periods[$month] = (int) str_replace('-', '', $month);
        }
        $groups = [];
        foreach ($totals as $row) {
            $model = (int) $row->ModelId;
            $day = substr((string) $row->SnapshotDate, 0, 10);
            $month = sprintf('%04d-%02d', $row->TimeChartYear, $row->TimeChartMonth);
            if (($dates[$model][$day]['version'] ?? null) !== (int) $row->VersionId || ! isset($periods[$month])) {
                throw new LogicException('Monthly Summary total is outside its pinned timeline.');
            }
            if (! self::withinCycle($dates[$model][$day]['horizon'], $periods[$month])) {
                throw new LogicException('Monthly Summary total is outside its five-month cycle.');
            }
            $key = json_encode([$model, $row->Family, ...($withCv ? [$row->CvState, $row->CvId] : [])], JSON_THROW_ON_ERROR);
            $groups[$key] ??= [
                'model_id' => $model, 'model' => $row->CarModelName, 'family' => $row->Family,
                ...($withCv ? ['cv' => $row->CvCode, 'cv_state' => (int) $row->CvState] : []),
                'cells' => [], 'coverage' => [],
            ];
            if (array_key_exists($month, $groups[$key]['cells'][$day] ?? [])) {
                throw new LogicException('Duplicate Monthly Summary total.');
            }
            $groups[$key]['cells'][$day][$month] = $row->Qty === null ? null : (string) $row->Qty;
            $groups[$key]['coverage'][$day][$month] = [
                'known' => (int) $row->KnownDetails, 'total' => (int) $row->TotalDetails,
            ];
        }
        uasort($groups, static fn (array $a, array $b): int => [$a['model'], $a['model_id'], $a['family'], $a['cv_state'] ?? 0, $a['cv'] ?? null]
            <=> [$b['model'], $b['model_id'], $b['family'], $b['cv_state'] ?? 0, $b['cv'] ?? null]);
        $columns = count($months) + ($withCv ? 5 : 4);
        $cells = 2 * max(0, count($groups) - 1) * $columns;
        foreach ($groups as $group) {
            $cells += (count($dates[$group['model_id']]) + 2) * $columns;
            if ($cells > 500000) {
                throw new ExportRejected('Monthly Summary terlalu besar. Persempit filter.');
            }
        }
        $pairs = [];
        foreach ($groups as &$group) {
            $model = $group['model_id'];
            if (! isset($pairs[$model])) {
                $pairs[$model] = [];
                $history = array_values($dates[$model]);
                foreach ($periods as $month => $period) {
                    $indices = [];
                    for ($index = count($history) - 1; $index >= 0; $index--) {
                        if (self::withinCycle($history[$index]['horizon'], $period)) {
                            $indices[] = $index;
                            if (count($indices) === 2) {
                                break;
                            }
                        }
                    }
                    $pairs[$model][$month] = array_reverse($indices);
                }
            }
            $rows = [];
            foreach ($dates[$group['model_id']] as $day => $snapshot) {
                $rows[] = [
                    'date' => $day, 'mo' => $snapshot['week'] === 1,
                    'qty' => $group['cells'][$day] ?? [], 'coverage' => $group['coverage'][$day] ?? [],
                ];
            }
            $group['rows'] = $rows;
            unset($group['cells'], $group['coverage']);
            $group['diff'] = [];
            $group['diff_rows'] = $pairs[$model];
            foreach ($pairs[$model] as $month => $indices) {
                $group['diff'][$month] = count($indices) === 2
                    ? self::difference(
                        $rows[$indices[0]]['qty'][$month] ?? null,
                        $rows[$indices[1]]['qty'][$month] ?? null,
                    )
                    : [null, null];
            }
        }
        unset($group);

        return array_values($groups);
    }
}
