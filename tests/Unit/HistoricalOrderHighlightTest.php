<?php

namespace Tests\Unit;

use App\Support\Exports\ExcelReportGenerator;
use App\Support\Exports\HistoricalOrderHighlight;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class HistoricalOrderHighlightTest extends TestCase
{
    public function test_only_changed_historical_values_are_revised(): void
    {
        $previous = $current = [];
        HistoricalOrderHighlight::record($previous, 'W2', '2026-10-26', '260', '12080');
        HistoricalOrderHighlight::record($current, 'W2', '2026-10-26', '340', '12160');

        $before = HistoricalOrderHighlight::previous($current, $previous, 'W2', '2026-10-26', '2026-11-16');
        self::assertTrue(HistoricalOrderHighlight::changed('340', $before[0]));
        self::assertTrue(HistoricalOrderHighlight::changed('12160', $before[1]));
        self::assertFalse(HistoricalOrderHighlight::changed('260.000', $before[0]));
        self::assertFalse(HistoricalOrderHighlight::changed(null, $before[0]));

        foreach (['2026-10-26', '2026-10-19', null] as $cutoff) {
            self::assertSame([null, null], HistoricalOrderHighlight::previous($current, $previous, 'W2', '2026-10-26', $cutoff));
        }
        self::assertSame('9DC3E6', HistoricalOrderHighlight::baseFill('2026-10-26', '2026-10-26'));
        self::assertSame('FFF2CC', HistoricalOrderHighlight::REVISED_FILL);
    }

    public function test_duplicate_or_mismatched_sr_dates_are_not_compared(): void
    {
        $current = $previous = [];
        HistoricalOrderHighlight::record($current, 'ETD', '2026-10-26', '340', '12160');
        HistoricalOrderHighlight::record($previous, 'ETD', '2026-10-19', '260', '12080');
        self::assertSame([null, null], HistoricalOrderHighlight::previous($current, $previous, 'ETD', '2026-10-26', '2026-11-16'));
        HistoricalOrderHighlight::record($previous, 'ETD', '2026-10-26', '260', '12080');
        self::assertSame([null, null], HistoricalOrderHighlight::previous($current, $previous, 'ETD', '2026-10-26', '2026-11-16'));
        $previous = [];
        HistoricalOrderHighlight::record($previous, 'ETD', '2026-10-26', '260', '12080');
        HistoricalOrderHighlight::record($current, 'ETD', '2026-10-26', '340', '12160');
        self::assertSame([null, null], HistoricalOrderHighlight::previous($current, $previous, 'ETD', '2026-10-26', '2026-11-16'));
    }

    public function test_weekly_spool_preserves_row_order_and_isolates_products(): void
    {
        $row = static fn (string $product, int $version, ?string $column, ?string $qty, ?string $cum, bool $order = true): array => [
            '_product' => $product, 'SnapshotVersionId' => $version, '_isOrder' => $order,
            '_column' => $column, 'SrIssueDate' => '2026-10-26', 'ActualUntilDate' => '2026-11-16',
            'OriginalQty' => $qty, 'OriginalCum' => $cum,
        ];
        $input = [
            $row('A', 1, 'W2', '260', '12080'),
            $row('A', 2, 'W2', null, null, false),
            $row('A', 3, 'W2', '340', '12080'),
            $row('A', 4, 'W2', '350', '12160'),
            $row('A', 4, 'W2', '350', '12160'), // duplicate current period
            $row('A', 5, 'W2', '360', '12170'), // duplicate previous period
            $row('A', 6, null, null, null), // displayed order, no comparable column
            $row('A', 7, 'W2', '380', '12190'),
            $row('B', 7, 'W2', '400', '12200'),
        ];
        $stream = fopen('php://temp', 'w+b');
        try {
            foreach ($input as $entry) {
                fwrite($stream, json_encode($entry, JSON_THROW_ON_ERROR)."\n");
            }
            rewind($stream);
            $class = new ReflectionClass(ExcelReportGenerator::class);
            $generator = $class->newInstanceWithoutConstructor();
            $output = iterator_to_array($class->getMethod('historicalRows')->invoke($generator, $stream), false);
            self::assertSame([
                [false, false], [false, false], [true, false], [false, false],
                [false, false], [false, false], [false, false], [false, false], [false, false],
            ], array_column($output, '_revised'));
            self::assertSame($input, array_map(static function (array $entry): array {
                unset($entry['_revised']);

                return $entry;
            }, $output));
        } finally {
            fclose($stream);
        }
    }
}
