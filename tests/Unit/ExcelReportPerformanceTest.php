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
        $model = ['name' => 'Model', 'title' => 'Model', 'rows' => 10000, 'columns' => [
            'first' => ['etd' => '2026-10-10'],
            'second' => ['etd' => '2026-10-17'],
        ]];
        [$sheet] = (new ReflectionMethod($generator, 'sheet'))->invoke($generator, $book, 1, $model);
        self::assertLessThan(100, count($sheet->getCellCollection()->getCoordinates()));
        self::assertSame('m/d', $sheet->getStyle('H5')->getNumberFormat()->getFormatCode());
        self::assertSame('F8CBAD', $sheet->getStyle('H5')->getFill()->getStartColor()->getRGB());
        self::assertSame('H6', $sheet->getFreezePane());
        $book->disconnectWorksheets();
    }

    public function test_unavailable_comparison_is_text_and_right_aligned(): void
    {
        $generator = new ExcelReportGenerator(new ExportDataProvider);
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $method = new ReflectionMethod($generator, 'writeComparisonValue');
        $method->invoke($generator, $sheet, 'H6', 'N/A', true);
        self::assertSame('N/A', $sheet->getCell('H6')->getValue());
        self::assertSame(DataType::TYPE_STRING, $sheet->getCell('H6')->getDataType());
        self::assertSame('right', $sheet->getStyle('H6')->getAlignment()->getHorizontal());
        $book->disconnectWorksheets();
    }
}
