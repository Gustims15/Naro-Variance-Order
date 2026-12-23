<?php

namespace App\Support\Dashboard;

use App\Support\Monthly\MonthlyDecimal;

final class DashboardOrderFamily
{
    /** Only publish complete, nonnegative family totals reconciled to the latest trend point. */
    public static function fromRows(?array $point, array $rows): array
    {
        $result = ['date' => $point['date'] ?? null, 'sr_dates' => $point['sr_dates'] ?? [],
            'etd_dates' => $point['etd_dates'] ?? [], 'total_qty' => null, 'items' => []];
        if ($point === null || ($point['qty'] ?? null) === null || $rows === []) {
            return $result;
        }
        $groups = [];
        foreach ($rows as $row) {
            if ($row['qty'] === null) {
                return $result;
            }
            $name = trim((string) ($row['family'] ?? ''));
            $name = $name === '' ? 'Tanpa Family' : $name;
            $groups[$name] = MonthlyDecimal::add($groups[$name] ?? '0', (string) $row['qty']);
        }

        $total = '0';
        $items = [];
        foreach ($groups as $family => $qty) {
            if (MonthlyDecimal::compare($qty, '0') < 0) {
                return $result;
            }
            $total = MonthlyDecimal::add($total, $qty);
            if (MonthlyDecimal::compare($qty, '0') > 0) {
                $items[] = ['family' => (string) $family, 'qty' => $qty];
            }
        }
        if (MonthlyDecimal::compare($total, (string) $point['qty']) !== 0) {
            return $result;
        }
        usort($items, static fn (array $a, array $b): int =>
            MonthlyDecimal::compare($b['qty'], $a['qty']) ?: strcmp($a['family'], $b['family']));

        return [...$result, 'total_qty' => $total, 'items' => $items];
    }
}
