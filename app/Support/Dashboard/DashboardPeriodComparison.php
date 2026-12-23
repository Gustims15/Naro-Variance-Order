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

    /** Every included CarMaker/CarLane/SR/ETD must occur exactly once in BOTH files. */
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
