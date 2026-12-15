<?php

use App\Support\Exports\ExcelReportGenerator;
use App\Support\Exports\ExcelReportNumbers;
use App\Support\Exports\ExportDataProvider;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\TestCase;

final class ExcelReportPerformanceTest extends TestCase
{
    public function test_sql_server_decimal_strings_preserve_zero_sign_and_precision(): void
    {
        self::assertTrue(ExcelReportNumbers::zero('.000'));
        self::assertTrue(ExcelReportNumbers::zero('-.000'));
        self::assertSame('-0.5', ExcelReportNumbers::ratio('-.125', '.250'));
        self::assertSame('0.333333333333', ExcelReportNumbers::ratio('1.000', '3.000'));
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        ExcelReportNumbers::write($sheet, 'A1', '.000');
        ExcelReportNumbers::write($sheet, 'A2', null);
        ExcelReportNumbers::write($sheet, 'A3', '1234567890123456.001');
        self::assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('A1')->getDataType());
        self::assertEquals(0, $sheet->getCell('A1')->getValue());
        self::assertFalse($sheet->cellExists('A2'));
        self::assertSame('1234567890123456.001', $sheet->getCell('A3')->getValue());
        self::assertSame(DataType::TYPE_STRING, $sheet->getCell('A3')->getDataType());
        $book->disconnectWorksheets();
    }

    public function test_column_styles_do_not_allocate_the_empty_report_rectangle(): void
    {
        $generator = new ExcelReportGenerator(new ExportDataProvider);
        $book = new Spreadsheet;
        $model = ['name' => 'Model', 'rows' => 10000, 'columns' => [
            'first' => ['2026-10-08', '2026-10-10', '0001', 0],
            'second' => ['2026-10-15', null, '0002', 0],
        ]];
        [$sheet] = (new ReflectionMethod($generator, 'sheet'))->invoke($generator, $book, 1, $model, ['name' => 'Customer'], 'Rekap');
        self::assertLessThan(100, count($sheet->getCellCollection()->getCoordinates()));
        self::assertSame('dd/mm/yyyy', $sheet->getStyle('H3')->getNumberFormat()->getFormatCode());
        self::assertSame('0001', $sheet->getCell('H4')->getValue());
        self::assertSame('FCE4D6', $sheet->getStyle('H5')->getFill()->getStartColor()->getRGB());
        self::assertSame('H6', $sheet->getFreezePane());
        $sheet->getCell('F6');
        self::assertTrue($sheet->getStyle('F6')->getAlignment()->getWrapText());
        self::assertFalse($sheet->getStyle('F5')->getAlignment()->getWrapText());
        $book->disconnectWorksheets();
    }

    public function test_actual_summary_keeps_the_first_actual_and_null_review_values(): void
    {
        $generator = new ExcelReportGenerator(new ExportDataProvider);
        $method = new ReflectionMethod($generator, 'summarize');
        $summary = [];
        $row = ['SrIssueDate' => '2026-10-08', '_column' => 'forecast', 'ActualSnapshotVersionId' => 2,
            'ActualVarianceDetailId' => 10, 'ActualEtdPort' => '2026-10-10', 'ActualSrNumber' => '0001',
            'ActualClassification' => 'NEW_ORDER', 'VarianceQty' => '10.000', 'ActualForecastQty' => '.000', 'ActualQty' => '10.000'];
        $method->invokeArgs($generator, [&$summary, $row]);
        self::assertSame('UNPLANNED', $summary['2026-10-08']['percent']);
        $row['VarianceQty'] = '99.000';
        $method->invokeArgs($generator, [&$summary, $row]);
        self::assertSame('10.000', $summary['2026-10-08']['delta']);
        $row['SrIssueDate'] = '2026-10-15';
        $row['ActualClassification'] = 'NEEDS_REVIEW';
        $method->invokeArgs($generator, [&$summary, $row]);
        self::assertNull($summary['2026-10-15']['delta']);
        self::assertNull($summary['2026-10-15']['percent']);
    }
}
