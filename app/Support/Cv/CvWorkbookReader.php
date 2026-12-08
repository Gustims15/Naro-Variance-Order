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
            throw new InvalidArgumentException('Select the worksheet, header row, and two distinct identifier columns.');
        }
        if ($originalFileName === '' || strlen($originalFileName) > 255 || ! mb_check_encoding($originalFileName, 'UTF-8')
            || preg_match('/\p{Cc}/u', $originalFileName) !== 0 || ! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException('The workbook path or original filename is invalid.');
        }

        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw new InvalidArgumentException('The workbook could not be fingerprinted.');
        }

        try {
            $reader = IOFactory::createReader(IOFactory::identify($path, [IOFactory::READER_XLSX, IOFactory::READER_XLS]));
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
            $reader->setLoadSheetsOnly($worksheet)->setReadDataOnly(true)->setReadEmptyCells(false)->setReadFilter($filter);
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
                    ? $this->issue('missing_worksheet', 'The selected worksheet was not found.', $worksheet, $headerRow, $productColumn)
                    : $this->issue('invalid_workbook', 'The file could not be read as XLSX or XLS.', $worksheet, $headerRow, $productColumn),
            ], $originalFileName, $hash);
        }

        try {
            if ($filter->rowLimitExceeded) {
                return CvChangeSet::workbook([], 0, 0, [], [
                    $this->issue('row_limit', "The workbook exceeds the {$maxDataRows} row import limit.", $worksheet, $headerRow + $maxDataRows + 1, $productColumn),
                ], $originalFileName, $hash);
            }
            $sheet = $workbook->getSheetByName($worksheet);
            if ($sheet === null || $sheet->getTitle() !== $worksheet) {
                return CvChangeSet::workbook([], 0, 0, [], [
                    $this->issue('missing_worksheet', 'The selected worksheet was not found.', $worksheet, $headerRow, $productColumn),
                ], $originalFileName, $hash);
            }

            return $this->extract($sheet, $headerRow, $productColumn, $cvColumn, $originalFileName, $hash);
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    private function extract(Worksheet $sheet, int $headerRow, string $productColumn, string $cvColumn, string $fileName, string $hash): CvChangeSet
    {
        $worksheet = $sheet->getTitle();
        $errors = [];
        foreach ([$productColumn => '/\AProduct No\.?\z/iu', $cvColumn => '/\ACV\z/iu'] as $column => $label) {
            $cell = $sheet->getCell($column.$headerRow);
            try {
                $header = CvIdentifier::excelText($cell);
                $header = preg_replace('/\A\p{Z}+|\p{Z}+\z/u', '', $header);
                if ($header === null || preg_match($label, $header) !== 1) {
                    throw new InvalidArgumentException('Header does not match the selected identifier column.');
                }
            } catch (InvalidArgumentException $e) {
                $errors[] = $this->issue('invalid_header', $e->getMessage(), $worksheet, $headerRow, $column);
            }
        }

        if ($errors !== []) {
            return CvChangeSet::workbook([], 0, 0, [], $errors, $fileName, $hash);
        }

        $rows = [];
        $warnings = [];
        $duplicates = 0;
        $input = 0;
        $lastRow = max($sheet->getHighestDataRow($productColumn), $sheet->getHighestDataRow($cvColumn));
        for ($row = $headerRow + 1; $row <= $lastRow; $row++) {
            $productCell = $sheet->cellExists($productColumn.$row) ? $sheet->getCell($productColumn.$row) : null;
            $cvCell = $sheet->cellExists($cvColumn.$row) ? $sheet->getCell($cvColumn.$row) : null;
            if ($productCell?->getValue() === null && $cvCell?->getValue() === null) {
                continue;
            }

            $input++;
            $productNo = $this->identifier($productCell, CvIdentifier::productNo(...), $worksheet, $row, $productColumn, $errors);
            $cvCode = $this->identifier($cvCell, CvIdentifier::cvCode(...), $worksheet, $row, $cvColumn, $errors);
            if ($productNo === null || $cvCode === null) {
                continue;
            }

            $key = 'p'.$productNo;
            if (! isset($rows[$key])) {
                $rows[$key] = ['productNo' => $productNo, 'cvCode' => $cvCode];

                continue;
            }

            $duplicates++;
            if ($rows[$key]['cvCode'] === $cvCode) {
                $warnings[] = $this->issue('duplicate_same_cv', 'This Product No repeats the same CV.', $worksheet, $row, $productColumn);
            } else {
                $errors[] = $this->issue('duplicate_conflict', 'This Product No also has a different CV.', $worksheet, $row, $cvColumn);
            }
        }

        if ($input === 0) {
            $errors[] = $this->issue('empty_workbook', 'The selected columns contain no mapping rows.', $worksheet, $headerRow + 1, $productColumn);
        }

        return CvChangeSet::workbook(array_values($rows), $input, $duplicates, $warnings, $errors, $fileName, $hash);
    }

    /** @param list<CvIssue> $errors */
    private function identifier(?Cell $cell, callable $normalize, string $worksheet, int $row, string $column, array &$errors): ?string
    {
        if ($cell === null || $cell->getValue() === null || $cell->getValue() === '') {
            $errors[] = $this->issue('missing_identifier', 'Identifier is required.', $worksheet, $row, $column);

            return null;
        }

        try {
            return $normalize(CvIdentifier::excelText($cell));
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
