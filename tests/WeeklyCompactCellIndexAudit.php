<?php

use App\Support\Monthly\CompactCellOffsetIndex;
use App\Support\Monthly\MonthlySpreadsheetCellCache;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Settings;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

require dirname(__DIR__).'/vendor/autoload.php';

function verify(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function checkIndex(): array
{
    $index = new CompactCellOffsetIndex;
    $reference = [];
    $sheet = ['phpspreadsheet.abcdef0123456.12345678.', 'phpspreadsheet.abcdef0123456.12345679.'];
    // Across pages, several coordinates with offset zero, distinct worksheets,
    // deletions, overwritten offsets, 64-bit values, and unknown PSR keys.
    $put = static function (string $key, int $offset) use ($index, &$reference): void {
        $reference[$key] = $offset;
        $index->set($key, $offset);
        verify($index->get($key) === $offset, 'Immediate index read mismatch.');
    };
    foreach ($sheet as $prefix) {
        for ($row = 1; $row <= 40; $row++) {
            for ($col = 1; $col <= 37; $col++) {
                $key = $prefix.Coordinate::stringFromColumnIndex($col).$row;
                $put($key, ($row + $col) % 3 === 0 ? 0 : $row * 32_000 + $col);
            }
        }
        $put($prefix.'XFD1048576', 5_000_000_000);
        $put($prefix.'XFE1048576', 31);
        $put($prefix.'A01', 32);
    }
    $put('unexpected.key.A1', 0);
    $put('unexpected.key.A2', 21);
    $put('1234', 63);
    foreach ($reference as $key => $offset) {
        $key = (string) $key;
        verify($index->get($key) === $offset, 'Index read mismatch: '.$key);
    }
    foreach (array_keys($reference) as $i => $key) {
        $key = (string) $key;
        if ($i % 3 === 0) {
            $index->delete($key);
            unset($reference[$key]);
            verify($index->get($key) === null, 'Deleted offset still visible.');
        } elseif ($i % 5 === 0) {
            $put($key, 5_000_000_001);
        }
    }
    foreach ($reference as $key => $offset) {
        verify($index->get((string) $key) === $offset, 'Index mismatch after mutation.');
    }
    verify($index->get($sheet[0].'A99999') === null, 'Unknown coordinate returned an offset.');
    $stats = $index->statistics();
    verify($stats['packed_pages'] > 0 && $stats['sparse_pages'] > 0 && $stats['fallback_entries'] > 0, 'Expected all storage paths.');
    $index->clear();
    foreach ($reference as $key => $offset) {
        verify($index->get((string) $key) === null, 'Clear failed.');
    }

    return $stats;
}

function workbook(string $directory, bool $compact): array
{
    $name = $compact ? 'compact' : 'original';
    $previous = Settings::getCache();
    $cache = new MonthlySpreadsheetCellCache($directory.DIRECTORY_SEPARATOR.$name.'.cache', 16 * 1024, compactOffsets: $compact);
    Settings::setCache($cache);
    $book = null;
    $writer = null;
    try {
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('NORA audit');
        for ($i = 0; $i < 2; $i++) {
            $sheet = $i === 0 ? $book->getActiveSheet() : $book->createSheet();
            $sheet->setTitle('Lane '.($i + 1));
            for ($row = 1; $row <= 96; $row++) {
                for ($col = 1; $col <= 40; $col++) {
                    if (($row + $col) % 11 === 0) {
                        continue;
                    }
                    $address = Coordinate::stringFromColumnIndex($col).$row;
                    if ($col === 1) {
                        $sheet->setCellValueExplicit($address, '000'.($row + $i), DataType::TYPE_STRING);
                    } else {
                        $sheet->setCellValueExplicit($address, ($row % 7) * 10 + $i, DataType::TYPE_NUMERIC);
                    }
                }
            }
            $sheet->setCellValue('B2', -125);
            $sheet->setCellValue('C3', 12.5);
            $sheet->setCellValue('B4', '=B2+C3');
            $sheet->getStyle('B2:C3')->getNumberFormat()->setFormatCode('#,##0.0');
            $sheet->getCellCollection()->delete('D4');
            $sheet->mergeCells('A100:C100');
            $sheet->setCellValue('A100', 'Merged');
        }
        $book->setActiveSheetIndex(0);
        $cache->beginSequentialSave();
        $writer = new Xlsx($book);
        $writer->setPreCalculateFormulas(false);
        $writer->setUseDiskCaching(true, $directory);
        $path = $directory.DIRECTORY_SEPARATOR.$name.'.xlsx';
        $writer->save($path);
        $stats = $cache->statistics();
        if ($compact) {
            verify($stats['offset_index']['packed_pages'] > 0, 'Real PhpSpreadsheet keys did not activate compact index.');
            verify($stats['offset_index']['fallback_entries'] === 0, 'Unexpected real worksheet key format.');
        }
        $zip = new ZipArchive;
        verify($zip->open($path) === true, 'Could not open generated XLSX.');
        try {
            $parts = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $part = $zip->getNameIndex($i);
                if (is_string($part) && str_starts_with($part, 'xl/') && str_ends_with($part, '.xml')) {
                    $xml = $zip->getFromIndex($i);
                    verify(is_string($xml), 'Could not read XML part.');
                    $parts[$part] = hash('sha256', $xml);
                }
            }
            ksort($parts);
            verify(count($parts) >= 5, 'Expected workbook XML parts.');

            return ['parts' => $parts, 'offset_index' => $stats['offset_index']];
        } finally {
            $zip->close();
        }
    } finally {
        unset($writer);
        $book?->disconnectWorksheets();
        unset($book);
        Settings::setCache($previous);
        verify($cache->clear(), 'Could not clear audit cell cache.');
    }
}

$directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nora-offset-audit-'.bin2hex(random_bytes(12));
mkdir($directory, 0700);
try {
    verify(PHP_INT_SIZE === 8, '64-bit PHP is needed for this audit.');
    $index = checkIndex();
    $original = workbook($directory, false);
    $compact = workbook($directory, true);
    verify($original['parts'] === $compact['parts'], 'Workbook XML differs between indexes.');
    echo json_encode([
        'index_checks' => $index,
        'original' => $original['offset_index'],
        'compact' => $compact['offset_index'],
        'identical_xml_parts' => array_keys($original['parts']),
        'status' => 'PASS',
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    foreach (new DirectoryIterator($directory) as $entry) {
        if ($entry->isFile() && ! $entry->isLink()) {
            unlink($entry->getPathname());
        }
    }
    rmdir($directory);
}
