<?php

namespace Tests\Unit;

use App\Support\Monthly\MonthlyReportFilter;
use App\Support\Monthly\MonthlySummaryDataProvider;
use App\Support\Monthly\MonthlySummaryExcelReportGenerator;
use App\Support\Monthly\MonthlySummaryRows;
use Illuminate\Database\SqlServerConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class MonthlySummaryTest extends TestCase
{
    private function timeline(): array
    {
        return [
            (object) ['ModelId' => 5, 'VersionId' => 36, 'SnapshotDate' => '2026-11-02', 'HorizonStart' => 202611, 'CycleWeek' => 1],
            (object) ['ModelId' => 5, 'VersionId' => 37, 'SnapshotDate' => '2026-11-09', 'HorizonStart' => 202612, 'CycleWeek' => 1],
            (object) ['ModelId' => 5, 'VersionId' => 38, 'SnapshotDate' => '2026-11-16', 'HorizonStart' => 202612, 'CycleWeek' => 2],
        ];
    }

    private function total(int $version, string $day, ?string $qty, int $month = 12, ?int $cvId = null,
        int $valid = 2, int $total = 2, string $family = 'BODY'): object
    {
        return (object) [
            'ModelId' => 5, 'CarModelName' => 'ELF', 'VersionId' => $version, 'SnapshotDate' => $day,
            'Family' => $family, 'TimeChartYear' => 2026, 'TimeChartMonth' => $month,
            'CvState' => $cvId === null ? 0 : 1, 'CvId' => $cvId, 'CvCode' => $cvId === null ? null : 'S'.$cvId,
            'Qty' => $qty, 'KnownDetails' => $valid, 'TotalDetails' => $total,
        ];
    }

    private function filter(array $extra = []): array
    {
        return array_replace([
            'summary_grouping' => 'family', 'customer_ids' => [4], 'model_ids' => [5],
            'start_period' => '2026-11', 'end_period' => '2027-02', 'families' => [], 'cv_ids' => [],
            'snapshot_version_ids' => [36, 37, 38],
        ], $extra);
    }

    public function test_month_range_handles_new_year_and_single_month(): void
    {
        self::assertSame(['2026-11', '2026-12', '2027-01', '2027-02'], MonthlySummaryRows::months('2026-11', '2027-02'));
        self::assertSame(['2027-02'], MonthlySummaryRows::months('2027-02', '2027-02'));
    }

    public function test_last_two_dates_only_and_mo_changes_with_horizon(): void
    {
        $data = MonthlySummaryRows::assemble($this->timeline(), [
            $this->total(36, '2026-11-02', '100.000'),
            $this->total(37, '2026-11-09', '200.000'),
            $this->total(38, '2026-11-16', '250.000', valid: 1, total: 2),
            $this->total(36, '2026-11-02', '0.000', 11),
        ], ['2026-11', '2026-12']);
        $group = $data[0];
        self::assertSame([true, true, false], array_column($group['rows'], 'mo'));
        self::assertSame(['50.000', '0.25'], $group['diff']['2026-12']);
        self::assertSame([null, null], $group['diff']['2026-11']);
        self::assertSame(['known' => 1, 'total' => 2], $group['rows'][2]['coverage']['2026-12']);
        self::assertSame('0.000', $group['rows'][0]['qty']['2026-11']);
        self::assertArrayNotHasKey('2026-11', $group['rows'][2]['qty']);
    }

    public function test_family_and_cv_groups_do_not_mix_and_missing_latest_is_not_skipped(): void
    {
        $groups = MonthlySummaryRows::assemble($this->timeline(), [
            $this->total(36, '2026-11-02', '100.000', cvId: 12),
            $this->total(37, '2026-11-09', '200.000', cvId: 12),
            $this->total(37, '2026-11-09', '10.000', cvId: 13),
            $this->total(38, '2026-11-16', '20.000', cvId: 13),
            $this->total(38, '2026-11-16', '0.000', family: 'ENGINE'),
        ], ['2026-12']);
        self::assertCount(3, $groups);
        self::assertSame('S12', $groups[0]['cv']);
        self::assertSame([null, null], $groups[0]['diff']['2026-12']);
        self::assertSame(['10.000', '1'], $groups[1]['diff']['2026-12']);
        self::assertSame('ENGINE', $groups[2]['family']);
        self::assertSame(['5.000', null], MonthlySummaryRows::difference('0.000', '5.000'));
        self::assertSame(['0.000', null], MonthlySummaryRows::difference('0.000', '0.000'));
    }

    public function test_filter_disallows_cv_in_family_mode(): void
    {
        Validator::swap(new Factory(new Translator(new ArrayLoader, 'en')));
        try {
            $this->expectException(ValidationException::class);
            MonthlyReportFilter::fromArray($this->filter(['cv_ids' => [12]]));
        } finally {
            Validator::clearResolvedInstances();
        }
    }

    public function test_summary_sql_uses_qty_range_and_pinned_cv_without_database(): void
    {
        DB::swap(new SqlServerConnection(static fn () => throw new \LogicException('Database access forbidden')));
        try {
            $method = new ReflectionMethod(MonthlySummaryDataProvider::class, 'totals');
            $query = $method->invoke(new MonthlySummaryDataProvider, $this->filter(), [36, 37, 38]);
            $sql = $query->toSql();
            self::assertStringContainsString('SUM(detail.OriginalQty)', $sql);
            self::assertStringContainsString('[summary_anchor].[SrIssueDate] = [s].[SnapshotDate]', $sql);
            self::assertStringContainsString('COUNT_BIG(*) = 1', $sql);
            self::assertStringContainsString('((period.TimeChartYear - summary_anchor.CycleYear) * 12 + period.TimeChartMonth - summary_anchor.CycleMonth) BETWEEN 0 AND ?', $sql);
            self::assertContains(4, $query->getBindings());
            $regularSql = \App\Support\Monthly\MonthlyReportDataProvider::monthlyOrderRows(
                ['start_period' => '2026-12'])->toSql();
            self::assertStringNotContainsString('summary_anchor', $regularSql);
            self::assertStringContainsString('period.TimeChartYear * 100 + period.TimeChartMonth) BETWEEN ? AND ?', $sql);
            self::assertStringContainsString('[v].[Id] in (36, 37, 38)', $sql);
            self::assertStringNotContainsString('OriginalCum', $sql);
            self::assertStringNotContainsString('DuplicateOfProductId', $sql);
            self::assertStringNotContainsString('strict_cv', $sql);
            $cvSql = $method->invoke(new MonthlySummaryDataProvider,
                $this->filter(['summary_grouping' => 'family_cv', 'cv_ids' => [12]]), [36, 37, 38])->toSql();
            self::assertStringContainsString('COUNT(DISTINCT mapping.CvId)', $cvSql);
            self::assertStringContainsString('[strict_cv].[CvId] in (12)', $cvSql);
            self::assertStringContainsString('[bound].[Id] in (?, ?, ?)', $cvSql);
        } finally {
            DB::clearResolvedInstances();
        }
    }

    public function test_excel_header_and_columns_change_only_in_cv_mode(): void
    {
        $generator = new MonthlySummaryExcelReportGenerator(new MonthlySummaryDataProvider);
        $months = ['2026-11', '2026-12'];
        foreach ([false, true] as $withCv) {
            $book = new Spreadsheet;
            try {
                $data = MonthlySummaryRows::assemble($this->timeline(), [
                    $this->total(37, '2026-11-09', '200.000', cvId: $withCv ? 12 : null),
                    $this->total(38, '2026-11-16', '250.000', cvId: $withCv ? 12 : null, valid: 1, total: 2),
                ], $months);
                $generator->writeWorkbook($book, ['months' => $months, 'groups' => $data, 'with_cv' => $withCv]);
                $sheet = $book->getActiveSheet();
                $date = $withCv ? 'D' : 'C';
                $mo = $withCv ? 'E' : 'D';
                $first = $withCv ? 'F' : 'E';
                $last = $withCv ? 'G' : 'F';
                self::assertSame($withCv ? 'CV' : 'SR ISSUE DATE', $sheet->getCell('C1')->getValue());
                self::assertSame('SR ISSUE DATE', $sheet->getCell($date.'1')->getValue());
                self::assertSame('MO', $sheet->getCell($mo.'2')->getValue());
                self::assertSame('MO', $sheet->getCell($mo.'3')->getValue());
                self::assertNull($sheet->getCell($mo.'4')->getValue());
                self::assertEquals(11, $sheet->getCell($first.'1')->getValue());
                self::assertEquals(12, $sheet->getCell($last.'1')->getValue());
                self::assertSame('Diff QTY', $sheet->getCell($date.'5')->getValue());
                self::assertEquals(50, $sheet->getCell($last.'5')->getValue());
                self::assertEquals(0.25, $sheet->getCell($last.'6')->getValue());
                self::assertSame('N/A', $sheet->getCell($first.'5')->getValue());
                self::assertStringContainsString('Qty tersedia', $sheet->getComment($last.'4')->getText()->getPlainText());
            } finally {
                $book->disconnectWorksheets();
            }
        }
    }

    public function test_rolling_months_use_one_header_and_two_blank_rows_between_groups(): void
    {
        $dates = ['2026-01-19', '2026-01-26', '2026-02-02', '2026-02-09', '2026-02-16',
            '2026-02-23', '2026-03-02', '2026-03-09', '2026-03-16'];
        $quantities = [
            [10, 22, 12, 13, 12], [123, 24, 123, 25, 31], [32, 4, 1, 4, 1],
            [5, 3, 5, 7, 1], [4, 24, 21, 3, 32], [1, 2, 2, 2, 2],
            [1, 12, 1, 1, 1], [1, 12, 14, 3, 5], [1, 12, 14, 2, 1],
        ];
        $months = MonthlySummaryRows::months('2026-03', '2026-08');
        $timeline = [];
        foreach ($dates as $i => $day) {
            $timeline[] = (object) [
                'ModelId' => 5, 'VersionId' => 36 + $i, 'SnapshotDate' => $day,
                'HorizonStart' => $i < 5 ? 202603 : 202604, 'CycleWeek' => $i < 5 ? $i + 1 : $i - 4,
            ];
        }
        $generator = new MonthlySummaryExcelReportGenerator(new MonthlySummaryDataProvider);
        foreach ([false, true] as $withCv) {
            $totals = [];
            foreach ($dates as $i => $day) {
                foreach ($quantities[$i] as $j => $qty) {
                    foreach ([0, 1] as $group) {
                        $totals[] = $this->total(36 + $i, $day, (string) $qty,
                            ($i < 5 ? 3 : 4) + $j,
                            cvId: $withCv ? 12 + $group : null,
                            family: $withCv || $group === 0 ? 'BODY' : 'ENGINE');
                    }
                }
            }
            $groups = MonthlySummaryRows::assemble($timeline, $totals, $months);
            self::assertCount(2, $groups);
            self::assertSame([true, false, false, false, false, true, false, false, false],
                array_column($groups[0]['rows'], 'mo'));
            self::assertSame([null, null], $groups[0]['diff']['2026-03']);
            self::assertEquals([-1, -0.333333333333], $groups[0]['diff']['2026-07']);
            self::assertEquals([-4, -0.8], $groups[0]['diff']['2026-08']);
            $book = new Spreadsheet;
            try {
                $generator->writeWorkbook($book, ['months' => $months, 'groups' => $groups, 'with_cv' => $withCv]);
                $sheet = $book->getActiveSheet();
                $first = $withCv ? 'F' : 'E';
                $next = $withCv ? 'G' : 'F';
                $last = $withCv ? 'K' : 'J';
                $date = $withCv ? 'D' : 'C';
                $mo = $withCv ? 'E' : 'D';
                self::assertEquals(3, $sheet->getCell($first.'1')->getValue());
                self::assertEquals(8, $sheet->getCell($last.'1')->getValue());
                self::assertEquals(10, $sheet->getCell($first.'2')->getValue());
                self::assertNull($sheet->getCell($last.'2')->getValue());
                self::assertSame('MO', $sheet->getCell($mo.'7')->getValue());
                self::assertNull($sheet->getCell($first.'7')->getValue());
                self::assertEquals(1, $sheet->getCell($next.'7')->getValue());
                self::assertEquals(2, $sheet->getCell($last.'7')->getValue());
                self::assertSame('Diff QTY', $sheet->getCell($date.'11')->getValue());
                self::assertSame('Diff %', $sheet->getCell($date.'12')->getValue());
                self::assertEquals(-4, $sheet->getCell($last.'11')->getValue());
                self::assertEquals(-0.8, $sheet->getCell($last.'12')->getValue());
                foreach ([13, 14] as $gap) {
                    for ($column = 1; $column <= ($withCv ? 11 : 10); $column++) {
                        $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($column).$gap;
                        self::assertNull($sheet->getCell($cell)->getValue());
                        self::assertSame('none', $sheet->getStyle($cell)->getFill()->getFillType());
                        self::assertSame('none', $sheet->getStyle($cell)->getBorders()->getTop()->getBorderStyle());
                    }
                }
                self::assertSame('ELF', $sheet->getCell('A15')->getValue());
                self::assertSame($withCv ? 'BODY' : 'ENGINE', $sheet->getCell('B15')->getValue());
                self::assertSame('Diff %', $sheet->getCell($date.'25')->getValue());
                self::assertSame(25, $sheet->getHighestDataRow());
            } finally {
                $book->disconnectWorksheets();
            }
        }
    }

    public function test_december_cycle_excludes_earlier_month_and_mo_uses_actual_week(): void
    {
        $dates = ['2026-10-19', '2026-10-26', '2026-11-02', '2026-11-09', '2026-11-16', '2026-11-23'];
        $periods = [];
        foreach ($dates as $i => $day) {
            $keys = $i < 5 ? [[2026, 12], [2027, 1]] : [[2027, 1], [2027, 2]];
            foreach ($keys as [$year, $month]) {
                $periods[] = (object) ['ModelId' => 5, 'VersionId' => 36 + $i, 'SnapshotDate' => $day,
                    'HorizonStart' => $i < 5 ? 202612 : 202701, 'CycleWeek' => $i < 5 ? $i + 1 : 1,
                    'TimeChartYear' => $year, 'TimeChartMonth' => $month];
            }
        }
        [$timeline, $months] = MonthlySummaryRows::timelineFromPeriods($periods);
        self::assertCount(6, $timeline);
        self::assertSame(['2026-12', '2027-01', '2027-02'], $months);
        $totals = [];
        foreach ($dates as $i => $day) {
            $total = $this->total(36 + $i, $day, '100', $i < 5 ? 12 : 1);
            if ($i === 5) {
                $total->TimeChartYear = 2027;
            }
            $totals[] = $total;
        }
        $group = MonthlySummaryRows::assemble($timeline, $totals, $months)[0];
        self::assertSame([true, false, false, false, false, true], array_column($group['rows'], 'mo'));
        self::assertArrayNotHasKey('2026-12', $group['rows'][5]['qty']);
        self::assertSame([null, null], $group['diff']['2026-12']);
        $cropped = MonthlySummaryRows::assemble([$timeline[1]], [$totals[1]], $months)[0];
        self::assertFalse($cropped['rows'][0]['mo']);
    }

    public function test_total_before_cycle_is_rejected(): void
    {
        $this->expectException(\LogicException::class);
        MonthlySummaryRows::assemble($this->timeline(), [
            $this->total(37, '2026-11-09', '100', 11),
        ], ['2026-11', '2026-12']);
    }

    public function test_five_calendar_months_cross_new_year_and_shift_without_limiting_global_header(): void
    {
        foreach ([202612, 202701, 202702, 202703, 202704] as $month) {
            self::assertTrue(MonthlySummaryRows::withinCycle(202612, $month));
        }
        self::assertFalse(MonthlySummaryRows::withinCycle(202612, 202611));
        self::assertFalse(MonthlySummaryRows::withinCycle(202612, 202705));
        self::assertFalse(MonthlySummaryRows::withinCycle(202612, 202700));
        self::assertTrue(MonthlySummaryRows::withinCycle(202701, 202705));
        $periods = [];
        foreach ([[36, '2026-10-19', 202612], [41, '2026-11-23', 202701]] as [$id, $day, $cycle]) {
            foreach ([202611, 202612, 202701, 202702, 202703, 202704, 202705, 202706] as $month) {
                if (MonthlySummaryRows::withinCycle($cycle, $month)) {
                    $periods[] = (object) ['ModelId' => 5, 'VersionId' => $id, 'SnapshotDate' => $day,
                        'HorizonStart' => $cycle, 'CycleWeek' => 1,
                        'TimeChartYear' => intdiv($month, 100), 'TimeChartMonth' => $month % 100];
                }
            }
        }
        [$timeline, $months] = MonthlySummaryRows::timelineFromPeriods($periods);
        self::assertCount(2, $timeline);
        self::assertSame(['2026-12', '2027-01', '2027-02', '2027-03', '2027-04', '2027-05'], $months);
        // A missing month stays missing; the sixth calendar month does not replace it.
        self::assertFalse(MonthlySummaryRows::withinCycle(202612, 202705));
    }

    public function test_sixth_month_cannot_enter_timeline(): void
    {
        $this->expectException(\LogicException::class);
        MonthlySummaryRows::timelineFromPeriods([(object) [
            'ModelId' => 5, 'VersionId' => 36, 'SnapshotDate' => '2026-10-19',
            'HorizonStart' => 202612, 'CycleWeek' => 1, 'TimeChartYear' => 2027, 'TimeChartMonth' => 5,
        ]]);
    }

    public function test_sixth_month_total_is_rejected_even_if_header_contains_it_for_another_cycle(): void
    {
        $total = $this->total(37, '2026-11-09', '100', 5);
        $total->TimeChartYear = 2027;
        $this->expectException(\LogicException::class);
        MonthlySummaryRows::assemble($this->timeline(), [$total], ['2026-12', '2027-05']);
    }
}
