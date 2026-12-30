<?php

use App\Support\Cv\CvUploadFile;
use App\Support\Cv\CvWorkbookLayout;
use App\Support\Cv\CvWorkbookReader;
use App\Support\Cv\CvXlsxReader;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
restore_exception_handler();

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$directory = sys_get_temp_dir().'/cv-formats-'.bin2hex(random_bytes(8));
mkdir($directory);
$files = [];
$save = function (string $extension, string $name, callable $populate) use ($directory, &$files): string {
    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet()->setTitle('Mapping');
    $sheet->fromArray([['Product No', 'CV']], null, 'A1');
    $populate($sheet);
    if ($extension === 'xlsm') {
        // Deliberately inert payload: verifies macro-enabled packaging and VBA exclusion.
        $book->setMacrosCode('CV audit inert VBA payload');
    }
    $path = $directory.'/'.$name.'.'.$extension;
    $files[] = $path;
    $writer = IOFactory::createWriter($book, $extension === 'xls' ? 'Xls' : 'Xlsx');
    $writer->setPreCalculateFormulas(false)->save($path);
    $book->disconnectWorksheets();

    return $path;
};
$read = fn (string $path, string $sheet = 'Mapping') => (new CvWorkbookReader)->read($path, basename($path), $sheet, 1, 'A', 'B', 25000);
$valid = fn ($file) => Validator::make(['file' => $file], ['file' => CvUploadFile::rules()]);

try {
    foreach (['xls', 'xlsx', 'xlsm'] as $extension) {
        $path = $save($extension, 'valid', function ($sheet): void {
            $sheet->setCellValueExplicit('A2', '00123', DataType::TYPE_STRING);
            $sheet->setCellValue('B2', 'CV-A');
            $sheet->setCellValue('A3', 42);
            $sheet->getStyle('A3')->getNumberFormat()->setFormatCode('00000');
            $sheet->setCellValue('B3', 'CV-B');
            $sheet->setCellValueExplicit('A4', '00123', DataType::TYPE_STRING);
            $sheet->setCellValue('B4', 'CV-A');
            $sheet->getParent()->createSheet()->setTitle('Ignored')->setCellValue('A1', 'Not CV data');
        });
        $validator = $valid(new UploadedFile($path, basename($path), null, null, true));
        check($validator->passes(), "$extension MIME/extension validation failed: ".$validator->errors()->toJson());
        $layout = (new CvWorkbookLayout)->identify($path);
        check(count($layout['sheets']) === 2 && count($layout['candidates']) === 1, "$extension layout detection changed");
        $result = $read($path);
        check($result->errors === [] && $result->rows === [
            ['productNo' => '00123', 'cvCode' => 'CV-A'],
            ['productNo' => '00042', 'cvCode' => 'CV-B'],
        ], "$extension identifier formatting changed");
        check($result->duplicates === 1 && $result->warnings[0]['code'] === 'duplicate_same_cv', "$extension duplicate handling changed");
        check($result->fileHash === hash_file('sha256', $path) && $result->originalFileName === basename($path), "$extension preview provenance changed");
        check($read($path, 'Missing')->errors[0]['code'] === 'missing_worksheet', "$extension missing worksheet validation changed");
        check($valid(new UploadedFile($path, 'mapping.csv', null, null, true))->fails(), "$extension accepted an invalid extension");

        if ($extension === 'xlsm') {
            $archive = new ZipArchive;
            check($archive->open($path) === true, 'XLSM archive missing');
            check(str_contains($archive->getFromName('[Content_Types].xml'), 'macroEnabled'), 'Fixture is not macro-enabled');
            check($archive->getFromName('xl/vbaProject.bin') === 'CV audit inert VBA payload', 'Fixture VBA payload missing');
            $archive->close();
            $book = (new CvXlsxReader)->load($path);
            check(! $book->hasMacros() && $book->getMacrosCode() === null, 'VBA payload was loaded');
            $book->disconnectWorksheets();
        }

        $boundary = $save($extension, 'boundary', fn ($sheet) => $sheet->fromArray([['LAST', 'CV']], null, 'A25001'));
        check($read($boundary)->errors === [] && $read($boundary)->inputRows === 1, "$extension rejected row 25000");
        $over = $save($extension, 'over-limit', fn ($sheet) => $sheet->fromArray([['EXCESS', 'CV']], null, 'A25002'));
        check($read($over)->errors[0]['code'] === 'row_limit', "$extension accepted row 25001");
        $conflict = $save($extension, 'conflict', fn ($sheet) => $sheet->fromArray([['P1', 'CV1'], ['P1', 'CV2']], null, 'A2'));
        check($read($conflict)->errors[0]['code'] === 'duplicate_conflict', "$extension conflict validation changed");
        $date = $save($extension, 'date', function ($sheet): void {
            $sheet->fromArray([[45000, 'CV']], null, 'A2');
            $sheet->getStyle('A2')->getNumberFormat()->setFormatCode('yyyy-mm-dd');
        });
        check($read($date)->errors[0]['code'] === 'invalid_identifier', "$extension date identifier accepted");
        $formula = $save($extension, 'formula', function ($sheet): void {
            $sheet->setCellValue('A2', '=1+1');
            $sheet->getCell('A2')->setCalculatedValue(777);
            $sheet->setCellValue('B2', 'CV');
        });
        if ($extension !== 'xls') {
            // Simulate a cached Excel result that differs from recalculating 1+1.
            $archive = new ZipArchive;
            $archive->open($formula);
            $xml = new DOMDocument;
            $xml->loadXML($archive->getFromName('xl/worksheets/sheet1.xml'));
            $xpath = new DOMXPath($xml);
            $cell = $xpath->query('//*[local-name()="c"][@r="A2"]')->item(0);
            $value = $cell->getElementsByTagName('v')->item(0);
            if ($value === null) {
                $value = $cell->appendChild($xml->createElementNS($cell->namespaceURI, 'v'));
            }
            $value->nodeValue = '777';
            $archive->addFromString('xl/worksheets/sheet1.xml', $xml->saveXML());
            $archive->close();
        }
        $result = $read($formula);
        // The XLS writer stores zero when precalculation is disabled.
        $expectedCache = $extension === 'xls' ? '0' : '777';
        check($result->errors === [] && $result->rows[0]['productNo'] === $expectedCache, "$extension formula cache mismatch: ".json_encode($result));
        check($result->warnings[0]['code'] === 'cached_formula_result', "$extension formula warning missing");
        $header = $save($extension, 'bad-header', fn ($sheet) => $sheet->setCellValue('A1', 'Wrong header'));
        check($read($header)->errors[0]['code'] === 'invalid_header', "$extension header validation changed");
        $mime = $extension === 'xls' ? 'application/vnd.ms-excel' : ($extension === 'xlsx'
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'application/vnd.ms-excel.sheet.macroEnabled.12');
        check($valid(UploadedFile::fake()->create("limit.$extension", 2048, $mime))->passes(), "$extension rejected 2 MB");
        check($valid(UploadedFile::fake()->create("over.$extension", 2049, $mime))->fails(), "$extension accepted more than 2 MB");
        echo strtoupper($extension).": validation, layout, preview data, identifiers, formula cache and row limits passed\n";
    }

    $text = $directory.'/fake.xlsm';
    $files[] = $text;
    file_put_contents($text, 'This is not an Excel workbook.');
    check($valid(new UploadedFile($text, 'fake.xlsm', null, null, true))->fails(), 'Renamed text file accepted');
    check($read($text)->errors[0]['code'] === 'invalid_workbook', 'Invalid workbook accepted');
    try {
        (new CvWorkbookLayout)->identify($text);
        throw new RuntimeException('Invalid layout accepted');
    } catch (ValidationException) {
    }

    foreach (['xlsx', 'xlsm'] as $extension) {
        $path = $save($extension, 'archive-limit', fn ($sheet) => $sheet->fromArray([['P', 'CV']], null, 'A2'));
        $archive = new ZipArchive;
        $archive->open($path);
        $archive->addFromString('oversized.txt', str_repeat('A', 24 * 1024 * 1024));
        $archive->close();
        try {
            (new CvWorkbookLayout)->identify($path);
            throw new RuntimeException("$extension archive expansion limit bypassed");
        } catch (ValidationException $exception) {
            check(str_contains($exception->errors()['file'][0], '24 MiB'), "$extension unexpected archive error");
        }
    }
    echo "Invalid content and archive expansion guards passed; VBA payload excluded. No database writes performed.\n";
} finally {
    foreach ($files as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    rmdir($directory);
}
