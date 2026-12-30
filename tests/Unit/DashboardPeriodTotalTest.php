<?php

namespace Tests\Unit;

use App\Support\Dashboard\DashboardPeriodComparison;
use PHPUnit\Framework\TestCase;

final class DashboardPeriodTotalTest extends TestCase
{
    public function test_selected_periods_are_summed_without_unrelated_periods(): void
    {
        $rows = [(object) ['PeriodId' => '1'], (object) ['PeriodId' => '2']];
        self::assertSame('110.125', DashboardPeriodComparison::periodTotal($rows, [1 => '100', 2 => '10.125', 3 => '500']));
        self::assertSame('0.000', DashboardPeriodComparison::periodTotal($rows, [1 => 0, 2 => '0.000']));
        self::assertNull(DashboardPeriodComparison::periodTotal($rows, [1 => 10]));
        self::assertNull(DashboardPeriodComparison::periodTotal($rows, [1 => 10, 2 => null]));
        self::assertNull(DashboardPeriodComparison::periodTotal([], []));
    }
}
