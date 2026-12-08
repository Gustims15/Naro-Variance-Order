<?php

namespace Tests\Feature;

use App\Support\Cv\CvWorkbookLayout;
use App\Support\Cv\CvWorkbookReader;
use Illuminate\Foundation\Testing\TestCase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\OLE;
use PhpOffice\PhpSpreadsheet\Shared\OLE\PPS\File;
use PhpOffice\PhpSpreadsheet\Shared\OLE\PPS\Root;
use PhpOffice\PhpSpreadsheet\Shared\OLERead;
use PhpOffice\PhpSpreadsheet\Shared\StringHelper;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use ZipArchive;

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
        $sheet->setCellValue('F8', '=1/0');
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
                ['productNo' => '00123', 'cvCode' => 'A01'],
                ['productNo' => 'CASE-13', 'cvCode' => '00007'],
            ], $input->rows);
            $this->assertSame(['duplicate_same_cv'], array_column($input->warnings, 'code'));
            $this->assertSame([5], array_column($input->warnings, 'row'));
            $this->assertSame(['C'], array_column($input->warnings, 'column'));
            $this->assertSame([6, 8, 10, 11, 12], array_column($input->errors, 'row'));
            $this->assertSame(['F', 'F', 'C', 'F', 'F'], array_column($input->errors, 'column'));
            $this->assertSame(['duplicate_conflict', 'invalid_identifier', 'missing_identifier', 'invalid_identifier', 'missing_identifier'], array_column($input->errors, 'code'));
            $this->assertSame(array_fill(0, 5, 'CV Source'), array_column($input->errors, 'worksheet'));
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
    public function test_formula_identifiers_use_only_the_typed_cache_stored_in_the_workbook(string $format): void
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Mapping');
        $sheet->fromArray([
            ['Product No', 'CV'],
            ['=1+1', '=1+1'],
            ['=1+1', '=1+1'],
            [42, '=1+1'],
            [null, 'Other'],
            ['Error', '=1+1'],
            ['Empty', '=1+1'],
            ['No cache', '=1+1'],
            ['Boolean', '=1+1'],
            ['Date', '=1+1'],
            ['Fraction', '=1+1'],
            ['Ambiguous', '=1+1'],
            ['Precision', '=1+1'],
            ['Zero', '=1+1'],
        ]);
        $sheet->setCellValueExplicit('A5', '42', DataType::TYPE_STRING);
        $sheet->getStyle('B3')->getNumberFormat()->setFormatCode('0000');
        $sheet->getStyle('B10')->getNumberFormat()->setFormatCode('yyyy-mm-dd');
        $sheet->getStyle('B12')->getNumberFormat()->setFormatCode('000-000');
        $caches = [
            'A2' => ['str', '00042'], 'B2' => ['str', '00 Ab é'],
            'A3' => ['n', 42], 'B3' => ['n', 7], 'B4' => ['str', '0007'],
            'B6' => ['e', '#DIV/0!'], 'B7' => ['str', ''], 'B8' => ['missing', null],
            'B9' => ['b', 1], 'B10' => ['n', 46000], 'B11' => ['n', 7.25],
            'B12' => ['n', 123], 'B13' => ['n', 1000000000000000], 'B14' => ['n', 0],
        ];
        $file = tempnam(sys_get_temp_dir(), 'cv-formula-');

        try {
            ($format === 'xlsx' ? new Xlsx($book) : new Xls($book))->setPreCalculateFormulas(false)->save($file);
            $this->storeFormulaCaches($file, $format, $caches);
            $input = app(CvWorkbookReader::class)->read($file, 'formula.'.$format, 'Mapping', 1, 'A', 'B');

            $this->assertSame([
                ['productNo' => '00042', 'cvCode' => '00 Ab é'],
                ['productNo' => '42', 'cvCode' => '0007'],
                ['productNo' => 'Zero', 'cvCode' => '0'],
            ], $input->rows);
            $this->assertSame(2, $input->duplicates);
            $this->assertSame(['cached_formula_result', 'duplicate_same_cv'], array_column($input->warnings, 'code'));
            $this->assertSame([2, 4], array_column($input->warnings, 'row'));
            $this->assertSame(['A', 'A'], array_column($input->warnings, 'column'));
            $this->assertStringContainsString('mungkin belum diperbarui', $input->warnings[0]['message']);
            $this->assertSame(range(5, 13), array_column($input->errors, 'row'));
            $this->assertSame(array_fill(0, 9, 'B'), array_column($input->errors, 'column'));
            $this->assertSame(array_fill(0, 9, 'Mapping'), array_column($input->errors, 'worksheet'));
            $this->assertSame(['duplicate_conflict', ...array_fill(0, 8, 'invalid_identifier')], array_column($input->errors, 'code'));
            foreach (['CV berbeda', 'kesalahan Excel', 'kosong atau belum tersimpan', 'kosong atau belum tersimpan', 'Jenis hasil rumus', 'Tanggal atau waktu', 'pecahan', 'Format angka ambigu', 'presisi'] as $index => $message) {
                $this->assertStringContainsString($message, $input->errors[$index]['message']);
            }
        } finally {
            $book->disconnectWorksheets();
            unlink($file);
        }
    }

    /**
     * @param  array<string, array{string, int|float|string|null}>  $caches
     */
    private function storeFormulaCaches(string $path, string $format, array $caches): void
    {
        if ($format === 'xlsx') {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $sheetPath = 'xl/worksheets/sheet1.xml';
            $xml = $zip->getFromName($sheetPath);
            foreach ($caches as $address => [$type, $value]) {
                $cell = $type === 'missing' ? '' : ' t="'.$type.'"';
                $cache = $type === 'missing' ? '' : '<v>'.htmlspecialchars((string) $value, ENT_XML1).'</v>';
                $xml = preg_replace('/(<c r="'.$address.'"[^>]*)(><f>1\+1<\/f>)(?:<v[^>]*\/>|<v>[^<]*<\/v>)?<\/c>/', '$1'.$cell.'$2'.$cache.'</c>', $xml, 1, $replacements);
                $this->assertSame(1, $replacements, $address);
            }
            $this->assertTrue($zip->addFromString($sheetPath, $xml));
            $this->assertTrue($zip->close());

            return;
        }

        $ole = new OLERead;
        $ole->read($path);
        $stream = $ole->getStream($ole->wrkbook);
        $output = '';
        $patched = [];
        for ($offset = 0; $offset + 4 <= strlen($stream); $offset += 4 + $size) {
            ['id' => $id, 'size' => $size] = unpack('vid/vsize', $stream, $offset);
            $record = substr($stream, $offset, 4 + $size);
            if ($id === 0x0006) {
                ['row' => $row, 'column' => $column] = unpack('vrow/vcolumn', $record, 4);
                $address = chr(ord('A') + $column).($row + 1);
                [$type, $value] = $caches[$address];
                $cache = match ($type) {
                    'n' => pack('e', $value),
                    'b' => pack('CCCvCv', 1, 0, $value, 0, 0, 0xFFFF),
                    'e' => pack('CCCvCv', 2, 0, 7, 0, 0, 0xFFFF),
                    'str' => pack('CCCvCv', $value === '' ? 3 : 0, 0, 0, 0, 0, 0xFFFF),
                    'missing' => pack('CCCvCv', 0, 0, 0, 0, 0, 0xFFFF),
                };
                $record = substr_replace($record, $cache, 10, 8);
                if ($type === 'str' && $value !== '') {
                    $result = StringHelper::UTF8toBIFF8UnicodeLong($value);
                    $record .= pack('vv', 0x0207, strlen($result)).$result;
                }
                $patched[] = $address;
            }
            $output .= $record;
        }
        $this->assertEqualsCanonicalizing(array_keys($caches), $patched);
        $workbook = new File(OLE::ascToUcs('Workbook'));
        $workbook->append($output);
        $root = new Root(0, 0, [$workbook]);
        $handle = fopen($path, 'wb');
        try {
            $this->assertTrue($root->save($handle));
        } finally {
            fclose($handle);
        }
    }

    #[DataProvider('formats')]
    public function test_numeric_identifiers_preserve_exact_values_and_share_text_duplicate_rules(string $format): void
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Mapping');
        $sheet->fromArray([
            ['Product No', 'CV'],
            [999999999999999, 12],
            [42, 7],
            ['00 Ab é', -9],
            [null, null],
            [1000000000000000, 'A'],
            ['Date', 46000],
            ['Fraction', 7.25],
            ['Boolean', true],
            ['Error', null],
            ['Ambiguous', 123],
            ['Missing', null],
        ]);
        $sheet->setCellValueExplicit('A13', '00042', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('B13', '0007', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('A14', ' 00042 ', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('B14', '7', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('A6', 1000000000000000, DataType::TYPE_NUMERIC);
        $sheet->setCellValueExplicit('B10', '#REF!', DataType::TYPE_ERROR);
        $sheet->getStyle('A3')->getNumberFormat()->setFormatCode('00000');
        $sheet->getStyle('B3')->getNumberFormat()->setFormatCode('0000');
        $sheet->getStyle('B4')->getNumberFormat()->setFormatCode('000');
        $sheet->getStyle('B7')->getNumberFormat()->setFormatCode('yyyy-mm-dd');
        $sheet->getStyle('B11')->getNumberFormat()->setFormatCode('000-000');
        $file = tempnam(sys_get_temp_dir(), 'cv-number-');

        try {
            ($format === 'xlsx' ? new Xlsx($book) : new Xls($book))->save($file);
            $input = app(CvWorkbookReader::class)->read($file, 'source.'.$format, 'Mapping', 1, 'A', 'B');

            $this->assertSame([
                ['productNo' => '999999999999999', 'cvCode' => '12'],
                ['productNo' => '00042', 'cvCode' => '0007'],
                ['productNo' => '00 Ab é', 'cvCode' => '-009'],
            ], $input->rows);
            $this->assertSame(12, $input->inputRows);
            $this->assertSame(2, $input->duplicates);
            $this->assertSame(['code' => 'duplicate_same_cv', 'worksheet' => 'Mapping', 'row' => 13, 'column' => 'A'], array_diff_key($input->warnings[0], ['message' => true]));
            $this->assertSame([6, 7, 8, 9, 10, 11, 12, 14], array_column($input->errors, 'row'));
            $this->assertSame(['A', 'B', 'B', 'B', 'B', 'B', 'B', 'B'], array_column($input->errors, 'column'));
            $this->assertSame([...array_fill(0, 6, 'invalid_identifier'), 'missing_identifier', 'duplicate_conflict'], array_column($input->errors, 'code'));
            foreach (['presisi', 'Tanggal atau waktu', 'pecahan', 'TRUE atau FALSE', 'kesalahan', 'Format angka ambigu', 'wajib diisi', 'CV berbeda'] as $index => $message) {
                $this->assertStringContainsString($message, $input->errors[$index]['message']);
            }
        } finally {
            $book->disconnectWorksheets();
            unlink($file);
        }
    }

    public function test_xlsx_rejects_source_values_that_php_spreadsheet_would_convert_to_integers(): void
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Mapping')->fromArray([
            ['Product No', 'CV'],
            [123, 'A'],
            [456, 'A'],
            [789, 'A'],
        ]);
        $file = tempnam(sys_get_temp_dir(), 'cv-raw-');

        try {
            (new Xlsx($book))->save($file);
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($file));
            $sheetXml = 'xl/worksheets/sheet1.xml';
            $xml = str_replace(
                ['<v>123</v>', '<c r="A3"><v>456</v></c>', '<v>789</v>'],
                ['<v>123.000000000000001</v>', '<c r="A3" t="d"><v>2026-12-08</v></c>', '<v>7.89E2</v>'],
                $zip->getFromName($sheetXml),
                $replacements,
            );
            $this->assertSame(3, $replacements);
            $this->assertTrue($zip->addFromString($sheetXml, $xml));
            $this->assertTrue($zip->close());

            $input = app(CvWorkbookReader::class)->read($file, 'source.xlsx', 'Mapping', 1, 'A', 'B');
            $this->assertSame([['productNo' => '789', 'cvCode' => 'A']], $input->rows);
            $this->assertSame([2, 3], array_column($input->errors, 'row'));
            $this->assertSame(['invalid_identifier', 'invalid_identifier'], array_column($input->errors, 'code'));
            $this->assertStringContainsString('presisi', $input->errors[0]['message']);
            $this->assertStringContainsString('Tanggal atau waktu', $input->errors[1]['message']);
        } finally {
            $book->disconnectWorksheets();
            unlink($file);
        }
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
