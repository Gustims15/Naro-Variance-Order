<?php

namespace App\Support\Cv;

use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

final class CvWorkbookReader
{
    public function read(
        string $path,
        string $originalFileName,
        string $worksheet,
        int $headerRow,
        string $productColumn,
        string $cvColumn,
        ?int $maxDataRows = null,
    ): CvChangeSet {
        $productColumn = strtoupper($productColumn);
        $cvColumn = strtoupper($cvColumn);
        $originalFileName = basename(str_replace('\\', '/', $originalFileName));
        if ($worksheet === '' || $headerRow < 1 || $headerRow > 1048576
            || ! $this->validColumn($productColumn) || ! $this->validColumn($cvColumn) || $productColumn === $cvColumn) {
            throw new InvalidArgumentException('Pilih worksheet, isi nomor baris judul yang valid, dan gunakan kolom Excel yang berbeda untuk Product No dan CV.');
        }
        if ($originalFileName === '' || strlen($originalFileName) > 255 || ! mb_check_encoding($originalFileName, 'UTF-8')
            || preg_match('/\p{Cc}/u', $originalFileName) !== 0 || ! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException('File tidak dapat diakses atau namanya tidak valid. Gunakan nama file yang lebih pendek dan unggah ulang.');
        }

        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw new InvalidArgumentException('File gagal diverifikasi. Simpan salinan file lalu unggah ulang.');
        }

        try {
            $format = IOFactory::identify($path, [IOFactory::READER_XLSX, IOFactory::READER_XLS]);
            $reader = $format === IOFactory::READER_XLSX ? new CvXlsxReader : new CvXlsReader;
            $filter = new class($headerRow, $productColumn, $cvColumn, $maxDataRows) implements IReadFilter
            {
                public bool $rowLimitExceeded = false;

                public function __construct(private int $headerRow, private string $productColumn, private string $cvColumn, private ?int $maxDataRows) {}

                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    if ($row < $this->headerRow || ($columnAddress !== $this->productColumn && $columnAddress !== $this->cvColumn)) {
                        return false;
                    }
                    if ($this->maxDataRows !== null && $row > $this->headerRow + $this->maxDataRows) {
                        $this->rowLimitExceeded = true;

                        return false;
                    }

                    return true;
                }
            };
            $reader->setLoadSheetsOnly($worksheet)->setReadEmptyCells(false)->setReadFilter($filter);
            $workbook = $reader->load($path);
        } catch (SpreadsheetException) {
            $missing = false;
            if (isset($reader)) {
                try {
                    $missing = ! in_array($worksheet, $reader->listWorksheetNames($path), true);
                } catch (SpreadsheetException) {
                    $missing = false;
                }
            }

            return CvChangeSet::workbook([], 0, 0, [], [
                $missing
                    ? $this->issue('missing_worksheet', 'Worksheet tidak ditemukan. Pilih worksheet yang tersedia di file Excel.', $worksheet, $headerRow, $productColumn)
                    : $this->issue('invalid_workbook', 'File Excel tidak dapat dibaca. Buka dan simpan ulang sebagai XLS, XLSX, atau XLSM, lalu unggah kembali.', $worksheet, $headerRow, $productColumn),
            ], $originalFileName, $hash);
        }

        try {
            if ($filter->rowLimitExceeded) {
                return CvChangeSet::workbook([], 0, 0, [], [
                    $this->issue('row_limit', "Data melebihi batas {$maxDataRows} baris. Kurangi jumlah baris atau bagi data ke beberapa file.", $worksheet, $headerRow + $maxDataRows + 1, $productColumn),
                ], $originalFileName, $hash);
            }
            $sheet = $workbook->getSheetByName($worksheet);
            if ($sheet === null || $sheet->getTitle() !== $worksheet) {
                return CvChangeSet::workbook([], 0, 0, [], [
                    $this->issue('missing_worksheet', 'Worksheet tidak ditemukan. Pilih worksheet yang tersedia di file Excel.', $worksheet, $headerRow, $productColumn),
                ], $originalFileName, $hash);
            }

            return $this->extract($sheet, $headerRow, $productColumn, $cvColumn, $originalFileName, $hash, $reader->identifierErrors, $reader->formulaResults);
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    /**
     * @param  array<string, string>  $identifierErrors
     * @param  array<string, int|float|string>  $formulaResults
     */
    private function extract(Worksheet $sheet, int $headerRow, string $productColumn, string $cvColumn, string $fileName, string $hash, array $identifierErrors, array $formulaResults): CvChangeSet
    {
        $worksheet = $sheet->getTitle();
        $errors = [];
        foreach ([$productColumn => 'Product No', $cvColumn => 'CV'] as $column => $label) {
            $cell = $sheet->getCell($column.$headerRow);
            try {
                $header = preg_replace('/\A\p{Z}+|\p{Z}+\z/u', '', CvIdentifier::excelText($cell));
            } catch (InvalidArgumentException) {
                $header = null;
            }
            $pattern = $column === $productColumn ? '/\AProduct No\.?\z/iu' : '/\ACV\z/iu';
            if (isset($identifierErrors[$column.$headerRow]) || isset($formulaResults[$column.$headerRow]) || $header === null || preg_match($pattern, $header) !== 1) {
                $errors[] = $this->issue('invalid_header', "Judul kolom tidak sesuai. Pilih kolom dengan judul teks \"{$label}\" pada baris ini.", $worksheet, $headerRow, $column);
            }
        }

        if ($errors !== []) {
            return CvChangeSet::workbook([], 0, 0, [], $errors, $fileName, $hash);
        }

        $rows = [];
        $warnings = [];
        $duplicates = 0;
        $input = 0;
        $formulaWarning = null;
        $lastRow = max($sheet->getHighestDataRow($productColumn), $sheet->getHighestDataRow($cvColumn));
        foreach (array_keys($identifierErrors) as $address) {
            [, $sourceRow] = Coordinate::coordinateFromString($address);
            $lastRow = max($lastRow, (int) $sourceRow);
        }
        for ($row = $headerRow + 1; $row <= $lastRow; $row++) {
            $productCell = $sheet->cellExists($productColumn.$row) ? $sheet->getCell($productColumn.$row) : null;
            $cvCell = $sheet->cellExists($cvColumn.$row) ? $sheet->getCell($cvColumn.$row) : null;
            $productError = $identifierErrors[$productColumn.$row] ?? null;
            $cvError = $identifierErrors[$cvColumn.$row] ?? null;
            if ($productCell?->getValue() === null && $cvCell?->getValue() === null && $productError === null && $cvError === null) {
                continue;
            }

            $input++;
            $productResult = $formulaResults[$productColumn.$row] ?? null;
            $cvResult = $formulaResults[$cvColumn.$row] ?? null;
            $productNo = $this->identifier($productCell, $productError, $productResult, CvIdentifier::productNo(...), $worksheet, $row, $productColumn, $errors);
            $cvCode = $this->identifier($cvCell, $cvError, $cvResult, CvIdentifier::cvCode(...), $worksheet, $row, $cvColumn, $errors);
            if ($productNo === null || $cvCode === null) {
                continue;
            }
            if ($formulaWarning === null && ($productResult !== null || $cvResult !== null)) {
                $formulaWarning = $this->issue('cached_formula_result', 'Identifier dari rumus memakai hasil terakhir yang tersimpan di Excel dan mungkin belum diperbarui. Jika hasilnya meragukan, hitung ulang di Excel, simpan file, lalu unggah kembali.', $worksheet, $row, $productResult !== null ? $productColumn : $cvColumn);
            }

            $key = 'p'.$productNo;
            if (! isset($rows[$key])) {
                $rows[$key] = ['productNo' => $productNo, 'cvCode' => $cvCode];

                continue;
            }

            $duplicates++;
            if ($rows[$key]['cvCode'] === $cvCode) {
                $warnings[] = $this->issue('duplicate_same_cv', 'Product No dan CV ini sudah muncul di baris lain. Hapus baris duplikat atau konfirmasi untuk melanjutkan.', $worksheet, $row, $productColumn);
            } else {
                $errors[] = $this->issue('duplicate_conflict', 'Product No ini memiliki CV berbeda di baris lain. Sisakan satu CV yang benar untuk Product No tersebut.', $worksheet, $row, $cvColumn);
            }
        }

        if ($input === 0) {
            $errors[] = $this->issue('empty_workbook', 'Tidak ada data mapping. Isi Product No dan CV di bawah judul kolom atau periksa posisi judul yang dipilih.', $worksheet, $headerRow + 1, $productColumn);
        }
        if ($formulaWarning !== null) {
            array_unshift($warnings, $formulaWarning);
        }

        return CvChangeSet::workbook(array_values($rows), $input, $duplicates, $warnings, $errors, $fileName, $hash);
    }

    /** @param list<CvIssue> $errors */
    private function identifier(?Cell $cell, ?string $sourceError, int|float|string|null $formulaResult, callable $normalize, string $worksheet, int $row, string $column, array &$errors): ?string
    {
        if ($sourceError !== null) {
            $errors[] = $this->issue('invalid_identifier', $sourceError, $worksheet, $row, $column);

            return null;
        }
        if ($cell === null || $cell->getValue() === null || $cell->getValue() === '') {
            $errors[] = $this->issue('missing_identifier', 'Sel wajib diisi. Masukkan Product No atau CV sesuai judul kolomnya.', $worksheet, $row, $column);

            return null;
        }

        try {
            return $normalize(CvIdentifier::excelIdentifier($cell, $formulaResult));
        } catch (InvalidArgumentException $exception) {
            $errors[] = $this->issue('invalid_identifier', $exception->getMessage(), $worksheet, $row, $column);

            return null;
        }
    }

    private function validColumn(string $column): bool
    {
        return preg_match('/\A[A-Z]{1,3}\z/', $column) === 1 && Coordinate::columnIndexFromString($column) <= 16384;
    }

    /** @return CvIssue */
    private function issue(string $code, string $message, string $worksheet, int $row, string $column): array
    {
        return compact('code', 'message', 'worksheet', 'row', 'column');
    }
}
