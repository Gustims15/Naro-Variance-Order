<?php

namespace App\Support\Cv;

use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use ZipArchive;

final class CvWorkbookLayout
{
    /**
     * @return array{sheets: list<string>, candidates: list<array{worksheet: string, header_row: int, product_column: string, cv_column: string}>}
     */
    public function identify(string $path): array
    {
        try {
            $format = IOFactory::identify($path, [IOFactory::READER_XLSX, IOFactory::READER_XLS]);
            if ($format === IOFactory::READER_XLSX) {
                $this->checkArchive($path);
            }

            $reader = $format === IOFactory::READER_XLSX ? new CvXlsxReader : IOFactory::createReader($format);
            $sheets = $reader->listWorksheetNames($path);
            if ($sheets === [] || count($sheets) > 32) {
                throw ValidationException::withMessages(['file' => 'Gunakan file Excel dengan 1 sampai 32 worksheet. Pindahkan data yang diperlukan ke file baru jika jumlahnya melebihi batas.']);
            }

            $reader->setReadDataOnly(true)->setReadFilter(new class implements IReadFilter
            {
                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return $row <= 30 && Coordinate::columnIndexFromString($columnAddress) <= 64;
                }
            });
            $book = $reader->load($path);
        } catch (SpreadsheetException) {
            throw ValidationException::withMessages(['file' => 'File Excel tidak dapat dibaca. Buka dan simpan ulang sebagai XLS, XLSX, atau XLSM, lalu unggah kembali.']);
        }

        $candidates = [];
        try {
            foreach ($book->getWorksheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator(1, min(30, $sheet->getHighestDataRow())) as $row) {
                    $products = [];
                    $cvs = [];
                    foreach ($row->getCellIterator('A', 'BL', true) as $cell) {
                        $label = $cell->getValue();
                        if (! is_string($label)) {
                            continue;
                        }
                        $label = preg_replace('/\A\p{Z}+|\p{Z}+\z/u', '', $label);
                        if ($label === null) {
                            continue;
                        }
                        if (preg_match('/\AProduct No\.?\z/iu', $label) === 1) {
                            $products[] = $cell->getColumn();
                        }
                        if (strcasecmp($label, 'CV') === 0) {
                            $cvs[] = $cell->getColumn();
                        }
                    }

                    foreach ($products as $product) {
                        foreach ($cvs as $cv) {
                            $candidates[] = [
                                'worksheet' => $sheet->getTitle(),
                                'header_row' => $row->getRowIndex(),
                                'product_column' => $product,
                                'cv_column' => $cv,
                            ];

                            if (count($candidates) === 2) {
                                return compact('sheets', 'candidates');
                            }
                        }
                    }
                }
            }

            return compact('sheets', 'candidates');
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function checkArchive(string $path): void
    {
        $archive = new ZipArchive;
        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            throw ValidationException::withMessages(['file' => 'Arsip XLSX/XLSM tidak dapat dibuka. Simpan ulang file dari Excel lalu unggah kembali.']);
        }
        try {
            $bytes = 0;
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $entry = $archive->statIndex($index);
                if ($entry === false || ($bytes += $entry['size']) > 24 * 1024 * 1024) {
                    throw ValidationException::withMessages(['file' => 'Ukuran XLSX/XLSM setelah diekstrak melebihi 24 MiB atau isinya tidak dapat dibaca. Salin data yang diperlukan ke file baru lalu unggah kembali.']);
                }
            }
        } finally {
            $archive->close();
        }
    }
}
