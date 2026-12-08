<?php

namespace Tests\Feature;

use App\Support\Cv\CvWorkbookLayout;
use App\Support\Cv\CvWorkbookReader;
use Illuminate\Foundation\Testing\TestCase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;

class CvWorkbookReaderTest extends TestCase
{
    #[DataProvider('formats')]
    public function test_explicit_layout_validates_identifiers_and_points_to_conflicts(string $format): void
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Ignore')->setCellValue('A1', '=1+1');
        $sheet = $book->createSheet()->setTitle('CV Source');
        $sheet->setCellValue('C3', 'Product No.');
        $sheet->setCellValue('F3', 'CV');
        $put = function (int $row, string $productNo, string $cv) use ($sheet): void {
            $sheet->setCellValueExplicit('C'.$row, $productNo, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('F'.$row, $cv, DataType::TYPE_STRING);
        };
        $put(4, "\u{3000}00Ab\u{00E9}\u{00A0}", 'A01');
        $put(5, "00Ab\u{00E9}", 'A01');
        $put(6, "00Ab\u{00E9}", 'a01');
        $put(7, "00abe\u{0301}", 'a01');
        $put(8, 'CASE-8', 'A01');
        $sheet->setCellValue('F8', '=1+1');
        $put(9, 'CASE-9', 'A01');
        $sheet->setCellValue('C9', 123);
        $sheet->getStyle('C9')->getNumberFormat()->setFormatCode('00000');
        $sheet->setCellValueExplicit('F10', 'A01', DataType::TYPE_STRING);
        $put(11, 'CASE-11', str_repeat("\u{00E9}", 26));
        $sheet->setCellValueExplicit('C12', 'CASE-12', DataType::TYPE_STRING);
        $put(13, 'CASE-13', '00007');
        $file = tempnam(sys_get_temp_dir(), 'cv-layout-');

        try {
            ($format === 'xlsx' ? new Xlsx($book) : new Xls($book))->save($file);
            $reader = app(CvWorkbookReader::class);
            $input = $reader->read($file, 'source.'.$format, 'CV Source', 3, 'C', 'F');

            $this->assertSame(10, $input->inputRows);
            $this->assertSame(2, $input->duplicates);
            $this->assertSame([
                ['productNo' => "00Ab\u{00E9}", 'cvCode' => 'A01'],
                ['productNo' => "00abe\u{0301}", 'cvCode' => 'a01'],
                ['productNo' => 'CASE-13', 'cvCode' => '00007'],
            ], $input->rows);
            $this->assertSame(['duplicate_same_cv'], array_column($input->warnings, 'code'));
            $this->assertSame([5], array_column($input->warnings, 'row'));
            $this->assertSame(['C'], array_column($input->warnings, 'column'));
            $this->assertSame([6, 8, 9, 10, 11, 12], array_column($input->errors, 'row'));
            $this->assertSame(['F', 'F', 'C', 'C', 'F', 'F'], array_column($input->errors, 'column'));
            $this->assertSame(['duplicate_conflict', 'invalid_identifier', 'invalid_identifier', 'missing_identifier', 'invalid_identifier', 'missing_identifier'], array_column($input->errors, 'code'));
            $this->assertSame(array_fill(0, 6, 'CV Source'), array_column($input->errors, 'worksheet'));
            $this->assertSame(hash_file('sha256', $file), $input->fileHash);

            $wrongHeader = $reader->read($file, 'source.'.$format, 'CV Source', 4, 'C', 'F');
            $this->assertSame(['invalid_header', 'invalid_header'], array_column($wrongHeader->errors, 'code'));
            $this->assertSame(['missing_worksheet'], array_column(
                $reader->read($file, 'source.'.$format, 'Nonexistent', 3, 'C', 'F')->errors,
                'code',
            ));
        } finally {
            $book->disconnectWorksheets();
            unlink($file);
        }
    }

    public static function formats(): iterable
    {
        yield 'XLSX' => ['xlsx'];
        yield 'XLS' => ['xls'];
    }

    #[DataProvider('formats')]
    public function test_automatic_header_requires_one_candidate_inside_the_scan_window(string $format): void
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Notes')->setCellValue('A1', 'CV');
        $sheet = $book->createSheet()->setTitle('Actual');
        $sheet->setCellValue('BK30', " \u{00A0}product no. ");
        $sheet->setCellValue('BL30', 'cv');
        $sheet->setCellValue('A31', 'Product No');
        $sheet->setCellValue('B31', 'CV');
        $sheet->setCellValue('BM30', 'CV');
        $file = tempnam(sys_get_temp_dir(), 'cv-header-');

        try {
            $writer = $format === 'xlsx' ? new Xlsx($book) : new Xls($book);
            $writer->save($file);
            $layout = app(CvWorkbookLayout::class);
            $this->assertSame([
                'sheets' => ['Notes', 'Actual'],
                'candidates' => [['worksheet' => 'Actual', 'header_row' => 30, 'product_column' => 'BK', 'cv_column' => 'BL']],
            ], $layout->identify($file));

            $sheet->setCellValue('A30', 'Product No');
            $writer->save($file);
            $this->assertCount(2, $layout->identify($file)['candidates']);

            $sheet->setCellValue('A30', '=A31');
            $sheet->setCellValue('BK30', null);
            $writer->save($file);
            $this->assertSame([], $layout->identify($file)['candidates']);
        } finally {
            $book->disconnectWorksheets();
            unlink($file);
        }
    }

    public function test_non_workbook_file_returns_an_error(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cv-corrupt-');
        try {
            file_put_contents($file, "Product No,CV\n0001,A\n");
            $input = app(CvWorkbookReader::class)->read($file, 'source.xlsx', 'Mapping', 1, 'A', 'B');
            $this->assertSame([], $input->rows);
            $this->assertSame(['invalid_workbook'], array_column($input->errors, 'code'));
        } finally {
            unlink($file);
        }
    }
}
